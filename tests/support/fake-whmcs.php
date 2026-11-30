<?php
// Stand-ins for the parts of WHMCS that the plain-PHP checks in tests/ touch: the database (WHMCS\Database\Capsule, a
// few tables kept in memory), the admin CSRF token (generate_token, check_token), the module log (logModuleCall), the
// activity log (logActivity) and the admins' email (sendAdminNotification). No WHMCS, no database server and no network.
//
// They do what the real ones do only as far as the connect code and the handler use them.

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

        /** Equality, and the two operators the handler uses: "like" (with %, as MySQL's, without regard to case) and ">=". */
        public function where($column, $operator = null, $value = null)
        {
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }

            $operator = strtolower((string) $operator);
            if (!in_array($operator, ['=', 'like', '>='], true)) {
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

                return Capsule::same($stored, $value);
            };

            return $this;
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

        public function value($column)
        {
            $row = $this->first();
            return $row === null ? null : $row->$column;
        }

        public function exists(): bool
        {
            return $this->matching() !== [];
        }

        public function insert(array $values): bool
        {
            Capsule::failIfAsked($this->table, $values['setting'] ?? null, $values['value'] ?? null);

            $row = (object) array_merge(['id' => Capsule::$nextId++], $values);
            Capsule::$tables[$this->table][$row->id] = $row;

            return true;
        }

        public function update(array $values): int
        {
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

        public static function table(string $name): FakeQuery
        {
            return new FakeQuery($name);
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

    function localAPI($command, $values = [], $adminUser = null)
    {
        return ['result' => 'error', 'message' => 'not available in the plain-PHP checks'];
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

    function sendAdminNotification($to, $subject, $messageBody, $deptid = 0, $appendAdminLink = true)
    {
        $GLOBALS['paymenthoodTestAdminNotifications'][] = ['to' => $to, 'subject' => $subject, 'body' => $messageBody];
    }
}
