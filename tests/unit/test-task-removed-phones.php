<?php
/**
 * Номера, исключённые из задачи при переотправке (ConnectorDB::addTaskResults, saveStateData,
 * startInboundPolling, resetStuckInbound).
 *
 * Работает без АТС и рабочей базы: классы ядра и модель заменены заглушками.
 * Запуск: php -f tests/unit/test-task-removed-phones.php
 */

namespace MikoPBX\Core\Workers {
    class WorkerBase
    {
        public $di;
    }
}

namespace MikoPBX\Common\Models {
    class PbxSettings
    {
        public static function getValueByKey(string $key): string
        {
            return 'UTC';
        }
    }
}

namespace Modules\ModuleAutoDialer\Lib {
    class Logger
    {
        public function writeInfo($data): void
        {
        }

        public function writeError($data): void
        {
        }
    }
}

namespace Modules\ModuleAutoDialer\Models {
    /** Результат выборки. */
    class Rows extends \ArrayObject
    {
        public function toArray(): array
        {
            return array_map(static function ($row) {
                return $row->toArray();
            }, $this->getArrayCopy());
        }
    }

    /** Константы модели задач. */
    class Tasks
    {
        public const STATE_OPEN = 0;
        public const TYPE_INNER_NUM_POLLING = 'polling';
    }

    /** Ответов опроса в тестах нет. */
    class PolingResults
    {
        public static function count($filter): int
        {
            return 0;
        }

        public static function find($filter): Rows
        {
            return new Rows([]);
        }
    }

    /**
     * Модель строк задачи в памяти.
     */
    class TaskResults
    {
        /** @var TaskResults[] */
        public static array $rows = [];
        public static int $lastId = 0;
        public $id;
        public $taskId;
        public $phoneId;
        public $clientId = '';
        public $phone;
        public $linkedId;
        public $result;
        public $state;
        public $cause;
        public $verboseCallId;
        public $params;
        public $changeTime;
        public $attemptNumber = 1;
        public $timeCallAllow;
        public $closeTime;
        public $timeOffsetMinutes;

        public static function find($filter): Rows
        {
            $bind = $filter['bind'];
            $conditions = $filter['conditions'] ?? $filter[0];

            return new Rows(array_values(array_filter(self::$rows, static function ($row) use ($bind, $conditions) {
                foreach (['taskId', 'phoneId', 'state'] as $field) {
                    if (isset($bind[$field]) && (string)$row->$field !== (string)$bind[$field]) {
                        return false;
                    }
                }
                if (strpos($conditions, 'closeTime = 0') !== false && (int)$row->closeTime !== 0) {
                    return false;
                }

                return !isset($bind['cutoff']) || $row->changeTime < $bind['cutoff'];
            })));
        }

        public static function findFirst($filter)
        {
            if (!is_array($filter)) {
                return self::$rows[$filter] ?? null;
            }
            $rows = array_filter(self::$rows, static function ($row) use ($filter) {
                return $row->phoneId === $filter['bind']['phoneId'] && (int)$row->taskId === (int)$filter['bind']['taskId'];
            });
            usort($rows, static function ($a, $b) {
                return [(int)$a->closeTime, -$a->id] <=> [(int)$b->closeTime, -$b->id];
            });

            return $rows[0] ?? null;
        }

        public function save(): bool
        {
            $this->id = $this->id ?? ++self::$lastId;
            self::$rows[$this->id] = $this;

            return true;
        }

        public function delete(): bool
        {
            unset(self::$rows[$this->id]);

            return true;
        }

        public function toArray(): array
        {
            return get_object_vars($this);
        }
    }
}

namespace {
    $stubDir = sys_get_temp_dir() . '/dialer-stub-' . getmypid();
    mkdir($stubDir);
    file_put_contents($stubDir . '/Globals.php', '<?php');
    set_include_path($stubDir);
    require_once __DIR__ . '/../lib/TestRunner.php';
    require_once __DIR__ . '/../../Lib/DialingWindow.php';
    require_once __DIR__ . '/../../Lib/InboundDepartureDate.php';
    require_once __DIR__ . '/../../bin/ConnectorDB.php';
    unlink($stubDir . '/Globals.php');
    rmdir($stubDir);

    use Modules\ModuleAutoDialer\bin\ConnectorDB;
    use Modules\ModuleAutoDialer\Lib\Logger;
    use Modules\ModuleAutoDialer\Models\TaskResults;

    /** Приёмник пакетной вставки номеров и захвата строки входящим вызовом. */
    class FakeDb
    {
        public function begin(): bool
        {
            return true;
        }

        public function commit(): bool
        {
            return true;
        }

        public function rollback(): bool
        {
            return true;
        }

        public function isUnderTransaction(): bool
        {
            return false;
        }

        public function execute(string $sql, array $binds): bool
        {
            if (strncmp($sql, 'UPDATE', 6) === 0) {
                $row = TaskResults::$rows[end($binds)];
                [$row->state, $row->linkedId, $row->verboseCallId, $row->changeTime] = $binds;

                return true;
            }
            if (strpos($sql, 'linkedId') !== false) {
                $row = new TaskResults();
                [$row->taskId, $row->phoneId, $row->phone, $row->clientId, $row->params, $row->state,
                    $row->result, $row->linkedId, $row->verboseCallId, $row->changeTime, $row->closeTime,
                    $row->attemptNumber] = $binds;

                return $row->save();
            }
            foreach (array_chunk($binds, 10) as $v) {
                $row = new TaskResults();
                [$row->taskId, $row->phoneId, $row->phone, $row->clientId, $row->params,
                    $row->state, $row->changeTime, $row->closeTime] = $v;
                $row->save();
            }

            return true;
        }
    }

    /** Менеджер моделей: запрос startInboundPolling отдаёт строки номера, задача на паузе. */
    class FakeManager
    {
        private array $rows = [];

        public function get(string $name): self
        {
            return $this;
        }

        public function createBuilder(array $parameters): self
        {
            $this->rows = [];
            foreach (TaskResults::find($parameters)->toArray() as $row) {
                $this->rows[] = $row + ['taskState' => '2', 'pollingId' => '3'];
            }

            return $this;
        }

        public function getQuery(): self
        {
            return $this;
        }

        public function execute(): self
        {
            return $this;
        }

        public function toArray(): array
        {
            return $this->rows;
        }
    }

    $class = new ReflectionClass(ConnectorDB::class);
    $worker = $class->newInstanceWithoutConstructor();
    foreach (['logger' => new Logger(), 'moduleDb' => new FakeDb()] as $name => $value) {
        $property = $class->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($worker, $value);
    }
    $worker->di = new FakeManager();
    $method = $class->getMethod('addTaskResults');
    $method->setAccessible(true);
    $removed = $class->getMethod('isRemovedRow');
    $removed->setAccessible(true);
    $resetStuck = $class->getMethod('resetStuckInbound');
    $resetStuck->setAccessible(true);

    $phone = '79995550401';
    $other = '79995550402';
    $sync = static function (array $phones) use ($method, $worker): void {
        $numbers = array_map(static function ($p) {
            return ['number' => $p, 'params' => ['speach' => gmdate('d.m.Y H:i:s')]];
        }, $phones);
        $error = null;
        $args = [['id' => 1, 'numbers' => $numbers], &$error];
        assertTrue($method->invokeArgs($worker, $args), 'Resync succeeded');
    };
    $rows = static function (string $p): array {
        return array_values(array_filter(TaskResults::$rows, static function ($r) use ($p) {
            return $r->phoneId === substr($p, -10);
        }));
    };
    $isRemoved = static function ($row) use ($removed): bool {
        return $removed->invoke(null, $row->params);
    };
    $reset = static function () use ($sync, $phone, $other): void {
        TaskResults::$rows = [];
        $sync([$phone, $other]);
    };
    $runner = new TestRunner('Task Removed Phones');

    $runner->run('Undialed row is deleted', function () use ($reset, $sync, $rows, $phone, $other): void {
        $reset();
        $sync([$other]);
        assertEq(0, count($rows($phone)), 'Undialed row removed');
        assertEq(1, count($rows($other)), 'Listed phone untouched');
    });

    $runner->run('Dialed row is kept, returned phone is dialed again', function () use ($reset, $sync, $rows, $isRemoved, $phone, $other): void {
        $reset();
        $row = $rows($phone)[0];
        $row->state = ConnectorDB::EVENT_END_CALL;
        $row->result = ConnectorDB::RESULT_FAIL_POLLING;
        $row->closeTime = 100;
        $row->changeTime = 100;
        $sync([$phone, $other]);
        assertEq(1, count($rows($phone)), 'Listed dialed phone is not inserted again');
        $sync([$other]);
        $sync([$other]);
        assertEq(1, count($rows($phone)), 'History row kept');
        assertTrue($isRemoved($row), 'History row marked');
        assertEq(ConnectorDB::RESULT_FAIL_POLLING, $row->result, 'Result unchanged');
        assertEq(gmdate('d.m.Y'), substr((string)(unserialize($row->params)['speach'] ?? ''), 0, 10), 'Original params kept');
        assertEq(100, $row->changeTime, 'changeTime unchanged');
        $sync([$phone, $other]);
        $sync([$phone, $other]);
        $now = $rows($phone);
        assertEq(2, count($now), 'One new row for the returned phone');
        assertEq(ConnectorDB::EVENT_CREATE_TASK, $now[1]->state, 'New row waits for dialing');
        assertFalse($isRemoved($now[1]), 'New row is not marked');
    });

    $retry = static function () use ($worker, $phone): void {
        $worker->saveStateData(ConnectorDB::EVENT_END_CALL, $phone, 1, [
            'DIALSTATUS' => 'NOANSWER', 'IS_CALLBACK' => '', 'TECH_CAUSE' => '', 'MAX_ATTEMPT' => 2,
        ]);
    };
    $runner->run('Phone removed during a call gets no retry', function () use ($reset, $sync, $rows, $isRemoved, $retry, $phone, $other): void {
        $reset();
        $rows($phone)[0]->state = ConnectorDB::EVENT_POLLING;
        $sync([$other]);
        $retry();
        assertEq(1, count($rows($phone)), 'No retry row');
        assertEq(ConnectorDB::RESULT_FAIL_POLLING, $rows($phone)[0]->result, 'Call result saved');

        $reset();
        $rows($phone)[0]->state = ConnectorDB::EVENT_POLLING;
        $sync([$other]);
        $sync([$phone, $other]);
        assertFalse($isRemoved($rows($phone)[0]), 'Mark is cleared when the phone returns during the call');
        $retry();
        assertEq(2, count($rows($phone)), 'Regular retry still works');
    });

    $runner->run('Row closed by an external signal is kept', function () use ($reset, $sync, $rows, $isRemoved, $phone, $other): void {
        $reset();
        $row = $rows($phone)[0];
        $row->result = ConnectorDB::RESULT_SUCCESS_EXTERNAL_SIGNAL;
        $row->closeTime = 100;
        $sync([$other]);
        assertEq(1, count($rows($phone)), 'Row with a result kept');
        assertTrue($isRemoved($row), 'Row marked');
    });

    $runner->run('Phone returned during a call is not dialed twice', function () use ($reset, $sync, $rows, $worker, $phone, $other): void {
        $reset();
        $rows($phone)[0]->state = ConnectorDB::EVENT_POLLING;
        $sync([$other]);
        $sync([$phone, $other]);
        $worker->saveStateData(ConnectorDB::EVENT_END_CALL, $phone, 1, [
            'DIALSTATUS' => 'NOANSWER', 'IS_CALLBACK' => '', 'TECH_CAUSE' => '', 'MAX_ATTEMPT' => 1,
        ]);
        $sync([$phone, $other]);
        assertEq(1, count($rows($phone)), 'Only the finished call row');
    });

    $runner->run('Inbound call of a removed phone starts no poll', function () use ($reset, $sync, $rows, $worker, $phone, $other): void {
        $call = static function () use ($worker, $phone): array {
            return $worker->startInboundPolling(substr($phone, -10), $phone, 'linked', 'C-1', ['3']);
        };
        $reset();
        $row = $rows($phone)[0];
        $row->state = ConnectorDB::EVENT_END_CALL;
        $row->result = ConnectorDB::RESULT_FAIL;
        $row->closeTime = 100;
        $sync([$other]);
        assertEq('phone removed from task', $call()['reason'] ?? '', 'Removed phone rejected');
        assertEq(1, count($rows($phone)), 'No inbound row created');
        $sync([$phone, $other]);
        assertEq(1, (int)($call()['taskId'] ?? 0), 'Returned phone accepted');
    });

    $runner->run('Stuck inbound row of a removed phone is not queued', function () use ($reset, $sync, $rows, $worker, $resetStuck, $phone, $other): void {
        $reset();
        foreach ([$phone, $other] as $p) {
            $rows($p)[0]->state = ConnectorDB::EVENT_INBOUND_POLLING;
        }
        $sync([$other]);
        foreach ([$phone, $other] as $p) {
            $rows($p)[0]->changeTime = 100;
        }
        $resetStuck->invoke($worker, 900);
        assertEq(0, count($rows($phone)), 'Removed phone is not queued for dialing');
        assertEq(ConnectorDB::EVENT_CREATE_TASK, $rows($other)[0]->state, 'Listed phone is queued again');
    });

    exit($runner->exitCode());
}
