<?php
// Stand-ins for the parts of WHMCS that the plain-PHP checks in tests/ touch: the database (WHMCS\Database\Capsule, a
// few tables kept in memory, and MySQL's named locks), the admin CSRF token (generate_token, check_token), the module log
// (logModuleCall), the gateway log (logTransaction), the activity log (logActivity), the admins' email
// (sendAdminNotification), WHMCS's API (localAPI, answered by paymenthoodFakeApi() where a check asks) and its
// addInvoicePayment(). No WHMCS, no database server and no network.
//
// They do what the real ones do only as far as the plugin uses them.

namespace WHMCS\Database {

    /** What get() gives: rows to loop over, or to key by a column. */
    class FakeRows implements \IteratorAggregate, \Countable
    {
        /** @var \stdClass[] */
        private $rows;

        public function __construct(array $rows)
        {
            $this->rows = array_values($rows);
        }

        public function getIterator(): \Iterator
        {
            return new \ArrayIterator($this->rows);
        }

        public function count(): int
        {
            return count($this->rows);
        }

        public function keyBy(string $column): array
        {
            $keyed = [];
            foreach ($this->rows as $row) {
                $keyed[$row->$column] = $row;
            }

            return $keyed;
        }
    }

    class FakeQuery
    {
        /** @var string */
        private $table;

        /** @var callable[] */
        private $filters = [];

        /** @var array{0: string, 1: bool}|null */
        private $order;

        public function __construct(string $table)
        {
            $this->table = $table;
        }

        /**
         * Equality, and the operators the plugin uses: "like" (with %, as MySQL's, without regard to case), ">=" (as
         * text, for dates) and ">" (as numbers, for amounts).
         */
        public function where($column, $operator = null, $value = null)
        {
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }

            $operator = strtolower((string) $operator);
            if (!in_array($operator, ['=', 'like', '>=', '>'], true)) {
                throw new \LogicException("The stand-in database has no operator '$operator'.");
            }

            $this->filters[] = function ($row) use ($column, $operator, $value) {
                $stored = $row->$column ?? null;
                if ($operator === 'like') {
                    $pattern = '/^' . str_replace('%', '.*', preg_quote((string) $value, '/')) . '$/is';
                    return preg_match($pattern, (string) $stored) === 1;
                }
                if ($operator === '>=') {
                    return strcmp((string) $stored, (string) $value) >= 0;
                }
                if ($operator === '>') {
                    return (float) $stored > (float) $value;
                }

                return Capsule::same($stored, $value);
            };

            return $this;
        }

        /** The columns a query reads: the stand-in's rows have them all. */
        public function select(...$columns)
        {
            return $this;
        }

        /** A column's values, keyed by another column where one is named (a plain array, where Laravel's is a collection). */
        public function pluck($column, $key = null): array
        {
            $values = [];
            foreach ($this->matching() as $row) {
                if ($key === null) {
                    $values[] = $row->$column ?? null;
                } else {
                    $values[$row->$key] = $row->$column ?? null;
                }
            }

            return $values;
        }

        public function whereIn($column, array $values)
        {
            $this->filters[] = function ($row) use ($column, $values) {
                foreach ($values as $value) {
                    if (Capsule::same($row->$column ?? null, $value)) {
                        return true;
                    }
                }
                return false;
            };

            return $this;
        }

        /** Knows "LOWER(column) = ?" and "TRIM(LOWER(column)) = ?", the two the plugin writes. */
        public function whereRaw(string $sql, array $bindings = [])
        {
            if (preg_match('/\A(TRIM\()?LOWER\((\w+)\)\)? = \?\z/', $sql, $match) !== 1) {
                throw new \LogicException('FakeQuery does not know this SQL: ' . $sql);
            }

            $column = $match[2];
            $trim = $match[1] !== '';
            $expected = (string) $bindings[0];
            $this->filters[] = function ($row) use ($column, $trim, $expected) {
                $value = strtolower((string) ($row->$column ?? ''));
                return ($trim ? trim($value) : $value) === $expected;
            };

            return $this;
        }

        public function orderBy($column, $direction = 'asc')
        {
            $this->order = [$column, strtolower($direction) === 'desc'];
            return $this;
        }

        public function orderByDesc($column)
        {
            return $this->orderBy($column, 'desc');
        }

        public function get(): FakeRows
        {
            return new FakeRows($this->matching());
        }

        public function first()
        {
            $rows = $this->matching();
            return $rows === [] ? null : $rows[0];
        }

        /** A column of the first row; null where the row has none, as a column a check did not fill is NULL. */
        public function value($column)
        {
            $row = $this->first();
            return $row === null ? null : ($row->$column ?? null);
        }

        public function exists(): bool
        {
            return $this->matching() !== [];
        }

        public function insert(array $values): bool
        {
            Capsule::failWriteIfAsked($this->table);
            Capsule::failIfAsked($this->table, $values['setting'] ?? null, $values['value'] ?? null);

            $row = (object) array_merge(['id' => Capsule::$nextId++], $values);
            Capsule::$tables[$this->table][$row->id] = $row;

            return true;
        }

        public function update(array $values): int
        {
            Capsule::failWriteIfAsked($this->table);
            $rows = $this->matching();
            foreach ($rows as $row) {
                Capsule::failIfAsked($this->table, $row->setting ?? null, $values['value'] ?? null);
                foreach ($values as $column => $value) {
                    $row->$column = $value;
                }
            }

            return count($rows);
        }

        public function delete(): int
        {
            $rows = $this->matching();
            foreach ($rows as $row) {
                unset(Capsule::$tables[$this->table][$row->id]);
            }

            return count($rows);
        }

        /** @return \stdClass[] */
        private function matching(): array
        {
            $rows = [];
            foreach (Capsule::$tables[$this->table] ?? [] as $row) {
                foreach ($this->filters as $filter) {
                    if (!$filter($row)) {
                        continue 2;
                    }
                }
                $rows[] = $row;
            }

            if ($this->order !== null) {
                [$column, $descending] = $this->order;
                usort($rows, function ($a, $b) use ($column, $descending) {
                    return $descending ? $b->$column <=> $a->$column : $a->$column <=> $b->$column;
                });
            }

            return $rows;
        }
    }

    class FakeConnection
    {
        /** Runs the callback; when it throws, the tables are put back as they were, as a database transaction does. */
        public function transaction(callable $callback)
        {
            $before = unserialize(serialize(Capsule::$tables));
            try {
                return $callback();
            } catch (\Throwable $e) {
                Capsule::$tables = $before;
                throw $e;
            }
        }
    }

    class Capsule
    {
        /** @var array<string, array<int, \stdClass>> Table name => rows by id. */
        public static $tables = [];

        /** @var int */
        public static $nextId = 1;

        /**
         * @var string|null A gateway setting whose write makes the "database" fail, with an error message that quotes
         *                  the value being written, as a real one's does.
         */
        public static $failOnSetting = null;

        /** @var int|null What MySQL's GET_LOCK answers: 1 taken, 0 timed out, null an error. */
        public static $lockResult = 1;

        /** @var string[] Every GET_LOCK and RELEASE_LOCK asked for, as "GET name" and "RELEASE name". */
        public static $lockCalls = [];

        /** @var string[] Tables whose every query fails, as with a database that went away. */
        public static $failingTables = [];

        /** @var string[] Tables that are read but whose writes fail, as with a full disk. */
        public static $failingWrites = [];

        public static function failWriteIfAsked(string $table): void
        {
            if (in_array($table, self::$failingWrites, true)) {
                throw new \RuntimeException("SQLSTATE[HY000]: General error: 1021 Disk full (the check failed writes of $table)");
            }
        }

        /**
         * A table, by its name alone: the stand-in has no "table as alias" and no join, so a query written with one fails
         * here as a column WHMCS does not have fails there.
         */
        public static function table(string $name): FakeQuery
        {
            if (in_array($name, self::$failingTables, true)) {
                throw new \RuntimeException("SQLSTATE[HY000] [2002] Connection refused (the check failed table $name)");
            }

            return new FakeQuery($name);
        }

        /** MySQL's named locks, as the invoice lock takes them. */
        public static function selectOne(string $sql, array $bindings = [])
        {
            if (stripos($sql, 'GET_LOCK') !== false) {
                self::$lockCalls[] = 'GET ' . $bindings[0];
                return (object) ['acquired' => self::$lockResult];
            }
            if (stripos($sql, 'RELEASE_LOCK') !== false) {
                self::$lockCalls[] = 'RELEASE ' . $bindings[0];
                return (object) ['released' => 1];
            }

            throw new \LogicException('The stand-in database does not know this SQL: ' . $sql);
        }

        public static function connection(): FakeConnection
        {
            return new FakeConnection();
        }

        /** The value of a gateway setting, or null when there is no such row. */
        public static function setting(string $setting)
        {
            return self::table('tblpaymentgateways')
                ->where('gateway', 'paymenthood')
                ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
                ->value('value');
        }

        /** All settings of the gateway, name => value, sorted by name. */
        public static function settings(): array
        {
            $settings = [];
            foreach (self::$tables['tblpaymentgateways'] ?? [] as $row) {
                if ($row->gateway === 'paymenthood') {
                    $settings[$row->setting] = $row->value;
                }
            }
            ksort($settings);

            return $settings;
        }

        /** As MySQL's default collation compares: text without regard to case. */
        public static function same($stored, $value): bool
        {
            return strcasecmp((string) $stored, (string) $value) === 0;
        }

        public static function failIfAsked(string $table, $setting, $value): void
        {
            if ($table === 'tblpaymentgateways' && self::$failOnSetting !== null && $setting === self::$failOnSetting) {
                throw new \RuntimeException(
                    'SQLSTATE[HY000]: General error (SQL: insert into `tblpaymentgateways` (`setting`, `value`) values ('
                    . $setting . ', ' . $value . '))'
                );
            }
        }
    }
}

namespace WHMCS {

    /** The visitor's WHMCS session: its values by name, as a check sets them. */
    class Session
    {
        public static function get($key)
        {
            return $GLOBALS['paymenthoodTestSession'][$key] ?? null;
        }
    }
}

namespace WHMCS\Language {

    /** WHMCS's installed client-area languages, each with its locale. */
    class ClientLanguage
    {
        public static function getLocales(): array
        {
            return [
                ['locale' => 'en_GB', 'language' => 'english', 'languageCode' => 'en'],
                ['locale' => 'pt_BR', 'language' => 'portuguese-br', 'languageCode' => 'pt'],
                ['locale' => 'fa_IR', 'language' => 'farsi', 'languageCode' => 'fa'],
            ];
        }
    }
}

namespace WHMCS\Config {

    /** WHMCS's settings (tblconfiguration), as the hooks read the system URL. */
    class Setting
    {
        public static function getValue($setting)
        {
            return \WHMCS\Database\Capsule::table('tblconfiguration')->where('setting', $setting)->value('value');
        }
    }
}

namespace {

    /** @var array[] Every call of logModuleCall(), for the check that no secret was ever logged. */
    $GLOBALS['paymenthoodTestLog'] = [];

    /** The CSRF token of the admin's session, as WHMCS would have made it. */
    $GLOBALS['paymenthoodTestCsrfToken'] = '3f6c1f0e9d8b7a65544332211f0e9d8c7b6a5f4e';

    /** @var array[] Every call of check_token(). */
    $GLOBALS['paymenthoodTestCheckTokenCalls'] = [];

    function logModuleCall($module, $action, $request = [], $response = [], $data = null, $replaceVars = [])
    {
        $GLOBALS['paymenthoodTestLog'][] = [
            'module' => $module,
            'action' => $action,
            'request' => $request,
            'response' => $response,
            'data' => $data,
        ];
    }

    function generate_token($type = 'form')
    {
        $token = $GLOBALS['paymenthoodTestCsrfToken'];
        if ($type === 'plain') {
            return $token;
        }

        return $type === 'link' ? '&token=' . $token : '<input type="hidden" name="token" value="' . $token . '" />';
    }

    /** WHMCS ends the request on a wrong token; here that is an exception a check can see. */
    function check_token($namespace = 'WHMCS.default', $token = null)
    {
        $GLOBALS['paymenthoodTestCheckTokenCalls'][] = [$namespace, $token];
        if ($token !== $GLOBALS['paymenthoodTestCsrfToken']) {
            throw new \RuntimeException('Invalid CSRF Protection Token');
        }

        return true;
    }

    // The gateway module asks for WHMCS's invoice and API functions when it is loaded.
    function addInvoiceRefund()
    {
    }

    /**
     * @var callable|null What answers WHMCS's API (localAPI) in a check: paymenthoodFakeApi() for invoices, orders and
     *                    transactions kept in the stand-in tables. None answers every command with an error.
     */
    $GLOBALS['paymenthoodTestLocalApi'] = null;

    /**
     * @var array<string, bool|int> Commands the stand-in API answers with an error, by name: true every call, a number
     *                              only that call of the command (1 the first), counted in paymenthoodTestApiCounts.
     */
    $GLOBALS['paymenthoodTestApiFailures'] = [];

    /** @var array<string, int> How often each command was given, for a failure of one call. */
    $GLOBALS['paymenthoodTestApiCounts'] = [];

    /** @var array<string, bool> Commands the stand-in API fails outright on, by name: an exception, as a database error. */
    $GLOBALS['paymenthoodTestApiThrows'] = [];

    /** @var array[] Every command the stand-in API was given. */
    $GLOBALS['paymenthoodTestApiCalls'] = [];

    function localAPI($command, $values = [], $adminUser = null)
    {
        if ($GLOBALS['paymenthoodTestLocalApi'] === null) {
            return ['result' => 'error', 'message' => 'not available in the plain-PHP checks'];
        }

        return call_user_func($GLOBALS['paymenthoodTestLocalApi'], $command, $values);
    }

    /**
     * WHMCS's API over the stand-in tables, as far as the plugin uses it: an invoice (tblinvoices: status, paymentmethod,
     * total, notes, userid; its balance is its total less the payments in tblaccounts; no currency, as WHMCS's GetInvoice names none:
     * an invoice's is its client's, tblclients.currency in tblcurrencies), its order (tblorders) and the ledger
     * (tblaccounts).
     */
    function paymenthoodFakeApi($command, $values)
    {
        $GLOBALS['paymenthoodTestApiCalls'][] = [$command, $values];
        $count = $GLOBALS['paymenthoodTestApiCounts'][$command] = ($GLOBALS['paymenthoodTestApiCounts'][$command] ?? 0) + 1;
        $failure = $GLOBALS['paymenthoodTestApiFailures'][$command] ?? false;
        if ($failure === true || $failure === $count) {
            return ['result' => 'error', 'message' => "$command refused by the check"];
        }
        if (!empty($GLOBALS['paymenthoodTestApiThrows'][$command])) {
            throw new \RuntimeException("$command failed outright in the check");
        }

        $tables = &\WHMCS\Database\Capsule::$tables;
        $invoice = isset($values['invoiceid']) ? ($tables['tblinvoices'][(int) $values['invoiceid']] ?? null) : null;
        switch ($command) {
            case 'GetInvoice':
                if ($invoice === null) {
                    return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
                }
                $paid = 0.0;
                foreach ($tables['tblaccounts'] ?? [] as $row) {
                    if ((int) $row->invoiceid === (int) $invoice->id) {
                        $paid += (float) ($row->amountin ?? 0);
                    }
                }
                return ['result' => 'success', 'invoiceid' => $invoice->id, 'userid' => $invoice->userid ?? 0,
                    'status' => $invoice->status, 'paymentmethod' => $invoice->paymentmethod ?? '',
                    'total' => $invoice->total ?? '0.00', 'notes' => $invoice->notes ?? '',
                    'balance' => number_format((float) ($invoice->total ?? 0) - $paid, 2, '.', '')];
            case 'UpdateInvoice':
                if ($invoice === null) {
                    return ['result' => 'error', 'message' => 'Invoice ID Not Found'];
                }
                foreach (['status', 'notes'] as $field) {
                    if (array_key_exists($field, $values)) {
                        $invoice->$field = $values[$field];
                    }
                }
                return ['result' => 'success', 'invoiceid' => $invoice->id];
            case 'AcceptOrder':
            case 'CancelOrder':
                $order = $tables['tblorders'][(int) $values['orderid']] ?? null;
                if ($order === null) {
                    return ['result' => 'error', 'message' => 'Order ID Not Found'];
                }
                $order->status = $command === 'AcceptOrder' ? 'Active' : 'Cancelled';
                return ['result' => 'success'];
            case 'AddTransaction':
                $id = \WHMCS\Database\Capsule::$nextId++;
                $tables['tblaccounts'][$id] = (object) ['id' => $id, 'gateway' => $values['paymentmethod'],
                    'userid' => $values['userid'] ?? 0, 'invoiceid' => $values['invoiceid'] ?? 0, 'transid' => $values['transid'] ?? '',
                    'description' => $values['description'] ?? '', 'amountin' => $values['amountin'] ?? '0.00',
                    'fees' => $values['fees'] ?? '0.00', 'amountout' => $values['amountout'] ?? '0.00'];
                return ['result' => 'success', 'transactionid' => $id];
            case 'UpdateTransaction':
                $row = $tables['tblaccounts'][(int) ($values['transactionid'] ?? 0)] ?? null;
                if ($row === null) {
                    return ['result' => 'error', 'message' => 'Transaction ID Not Found'];
                }
                foreach ($values as $field => $value) {
                    if ($field !== 'transactionid') {
                        $row->$field = $value;
                    }
                }
                return ['result' => 'success', 'transactionid' => $row->id];
            case 'SendEmail':
                return ['result' => 'success'];
        }

        return ['result' => 'error', 'message' => "The stand-in API has no $command"];
    }

    /** @var bool Whether addInvoicePayment() fails, as WHMCS's may (a database error). */
    $GLOBALS['paymenthoodTestAddInvoicePaymentFails'] = false;

    /** WHMCS's addInvoicePayment(): the payment in the ledger, and the invoice Paid once it is paid in full. */
    function addInvoicePayment($invoiceId, $transid, $amount, $fees, $gateway, $noEmail = false, $date = null)
    {
        if ($GLOBALS['paymenthoodTestAddInvoicePaymentFails']) {
            throw new \RuntimeException('addInvoicePayment failed in the check');
        }

        $tables = &\WHMCS\Database\Capsule::$tables;
        $id = \WHMCS\Database\Capsule::$nextId++;
        $invoice = $tables['tblinvoices'][(int) $invoiceId];
        $tables['tblaccounts'][$id] = (object) ['id' => $id, 'gateway' => $gateway, 'userid' => $invoice->userid ?? 0,
            'invoiceid' => (int) $invoiceId, 'transid' => $transid, 'description' => 'Invoice Payment',
            'amountin' => number_format((float) $amount, 2, '.', ''), 'fees' => number_format((float) $fees, 2, '.', ''),
            'amountout' => '0.00'];

        $paid = 0.0;
        foreach ($tables['tblaccounts'] as $row) {
            if ((int) $row->invoiceid === (int) $invoiceId) {
                $paid += (float) $row->amountin;
            }
        }
        if ($paid + 0.005 >= (float) ($invoice->total ?? 0)) {
            $invoice->status = 'Paid';
        }

        return true;
    }

    /** @var array[] Every entry of WHMCS's gateway log (logTransaction()). */
    $GLOBALS['paymenthoodTestTransactionLog'] = [];

    function logTransaction($gateway, $data, $result)
    {
        $GLOBALS['paymenthoodTestTransactionLog'][] = ['gateway' => $gateway, 'result' => $result];
    }

    /** WHMCS's activity log: a row in tblactivitylog, dated now. */
    function logActivity($description, $clientId = 0, $opts = [])
    {
        $id = \WHMCS\Database\Capsule::$nextId++;
        \WHMCS\Database\Capsule::$tables['tblactivitylog'][$id] = (object) [
            'id' => $id, 'date' => date('Y-m-d H:i:s'), 'description' => $description, 'userid' => $clientId,
        ];
    }

    /** @var array[] Every email sendAdminNotification() would have sent. */
    $GLOBALS['paymenthoodTestAdminNotifications'] = [];

    /** @var bool Whether sendAdminNotification() fails, as WHMCS's may (its mail settings, the database). */
    $GLOBALS['paymenthoodTestAdminNotificationFails'] = false;

    function sendAdminNotification($to, $subject, $messageBody, $deptid = 0, $appendAdminLink = true)
    {
        if ($GLOBALS['paymenthoodTestAdminNotificationFails']) {
            throw new \RuntimeException('sendAdminNotification failed in the check');
        }

        $GLOBALS['paymenthoodTestAdminNotifications'][] = ['to' => $to, 'subject' => $subject, 'body' => $messageBody];
    }
}
