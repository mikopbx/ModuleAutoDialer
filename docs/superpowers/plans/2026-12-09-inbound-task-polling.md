# Inbound Task Polling Implementation Plan

**Goal:** An inbound call from a passenger runs the poll of the passenger's own dialing task
when the departure date in `params.speach` is today, records the answers as the passenger's
decision, and stops further dialing of that number.

**Architecture:** A manually wired AGI script (`agi-bin/inbound-confirm.php`) asks
`ConnectorDB` to claim the number's row in a matching task, puts the task context on the
channel and jumps into the existing `dialer-polling` contexts. The row goes through the
existing state machine with one new state (`InboundPolling`) and is always closed with
`SUCCESS_POLLING` without a retry. Answers get a `-` prefix. Key `2`, three timeouts and
three invalid inputs return the call to the route through `Return()`.

**Tech Stack:** PHP 7.4+ (module code), Phalcon models over SQLite, Asterisk dialplan and
AGI, the standalone PHP test runner in `tests/lib/`.

Design: `docs/superpowers/specs/2026-12-09-inbound-task-polling-design.md`

## Status (2026-12-09)

- Code of tasks 1–7 is written, `php -l` is clean, `git diff --check` is clean.
- Test PBX (`serber@boffart.miko.ru`): the module was disabled; it is enabled again
  (`EnableModuleAction`), its data lives in `db/module.db`, a copy of the main DB before the
  enable is kept in `/tmp/mikopbx.db.before-autodialer-enable-20261209`.
- `php tests/run-all.php unit` on the test PBX: 11 files passed (the 3 new ones included).
- `php tests/e2e/test-inbound-polling.php` on the test PBX: 7 sections, 75 assertions passed.
  The E2E does not use the `-custom` sub-context: the call is placed with AMI Originate into
  two temporary dialplan applications (`Gosub` → AGI → `Return` → route), created and removed
  by the test.
- Not verified on a live route: the real provider sub-context `[<provider>-custom]` with
  MikoPBX's own `GosubIf`. The mechanism is the same as in the E2E (`Gosub` frame + `Return`).
- Task 8 (rollout to the client PBX) and Task 9 (commit) are not started.

## Global Constraints

- PHP 7.4 compatible code: no `str_contains`, `match`, `?->`, `enum`, `readonly`.
- Comments in code are Russian; names follow the module conventions.
- Outbound dialing and outbound polls must not change: every new dialplan line is guarded
  by `M_INBOUND`, which only the inbound script sets.
- No schema change. `InboundPolling` is a new value of the existing `state` column.
- `polling=` is mandatory for the script; without it the robot never starts.
- Do not add the unrelated untracked files `amd.md`, `uzbek.md`,
  `tests/test-rhvoice-reproduce.php` to a commit.
- `git commit` and `git push` only with the user's explicit permission.

---

### Task 1: Departure date parser

**Files:**
- Create: `Lib/InboundDepartureDate.php`
- Create: `tests/unit/test-inbound-departure-date.php`
- Modify: `tests/run-all.php` (`$unitTests`)

**Interfaces:**
- Produces: `InboundDepartureDate::parse(string $speach): ?array` — `['y', 'm', 'd']` or `null`.
- Produces: `InboundDepartureDate::isToday(string $speach, string $timeZone = ''): bool` —
  an empty `$timeZone` means the PBX timezone (`PBXTimezone`).

- [ ] **Step 1: Write the failing test**

The test follows the local pattern of `tests/unit/test-dialing-window.php` (no `Globals.php`):

```php
<?php

require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../../Lib/InboundDepartureDate.php';

use Modules\ModuleAutoDialer\Lib\InboundDepartureDate;

$runner = new TestRunner('Inbound Departure Date');

$runner->run('Parses the 1C DDT form', function (): void {
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('9 декабря 2026 г. 20:55:00'), 'day without leading zero');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 15], InboundDepartureDate::parse('15 декабря 2026 г. 18:33:00'), 'two-digit day');
    assertEq(['y' => 2026, 'm' => 5, 'd' => 1], InboundDepartureDate::parse('1 мая 2026 г. 6:05:00'), 'May');
});

$runner->run('Parses numeric and English forms', function (): void {
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('09.12.2026 14:30:00'), 'numeric date and time');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('09.12.2026'), 'numeric date');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('9 December 2026 20:55'), 'English month');
});

$runner->run('Rejects unknown values', function (): void {
    assertEq(null, InboundDepartureDate::parse(''), 'empty');
    assertEq(null, InboundDepartureDate::parse('завтра'), 'no date');
    assertEq(null, InboundDepartureDate::parse('32 декабря 2026 г.'), 'invalid day');
    assertEq(null, InboundDepartureDate::parse('9 декабрь 2026 г.'), 'unknown month');
});

$runner->run('Compares with today in the given timezone', function (): void {
    $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $today = $now->format('j ') . $months[(int)$now->format('n')] . $now->format(' Y') . ' г. 12:00:00';
    $next = $now->modify('+1 day');
    $tomorrow = $next->format('j ') . $months[(int)$next->format('n')] . $next->format(' Y') . ' г. 12:00:00';
    assertTrue(InboundDepartureDate::isToday($today, 'UTC'), 'today matches');
    assertFalse(InboundDepartureDate::isToday($tomorrow, 'UTC'), 'tomorrow does not match');
    assertFalse(InboundDepartureDate::isToday('', 'UTC'), 'empty value does not match');
});

exit($runner->exitCode());
```

- [ ] **Step 2: Run the test and watch it fail**

`php tests/unit/test-inbound-departure-date.php` — the file include fails: the class does
not exist yet.

- [ ] **Step 3: Implement the parser**

```php
<?php
/*License header as in Lib/DialingWindow.php*/

namespace Modules\ModuleAutoDialer\Lib;

use MikoPBX\Common\Models\PbxSettings;

/**
 * Дата отправления из параметра speach строки задачи.
 * 1С передаёт Формат(ВремяОтправления, "ДЛФ=DDT"): "9 декабря 2026 г. 20:55:00".
 */
class InboundDepartureDate
{
    /** Названия месяцев в родительном падеже (1С, русский язык). */
    private const MONTHS_RU = [
        'января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6,
        'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12,
    ];

    /** Запасной вариант — английские названия. */
    private const MONTHS_EN = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
    ];

    /**
     * Возвращает ['y' => год, 'm' => месяц, 'd' => день] или null, если дата не распознана.
     * @param string $speach
     * @return array|null
     */
    public static function parse(string $speach): ?array
    {
        $speach = trim(str_replace("\xC2\xA0", ' ', $speach));
        $day = 0;
        $month = 0;
        $year = 0;
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/u', $speach, $m) === 1) {
            // 09.12.2026 14:30:00
            $day = (int)$m[1];
            $month = (int)$m[2];
            $year = (int)$m[3];
        } elseif (preg_match('/(\d{1,2})\s+([A-Za-zА-Яа-яЁё]+)\s+(\d{4})/u', $speach, $m) === 1) {
            // 9 декабря 2026 г. 20:55:00
            $day = (int)$m[1];
            $name = mb_strtolower($m[2], 'UTF-8');
            $month = self::MONTHS_RU[$name] ?? self::MONTHS_EN[$name] ?? 0;
            $year = (int)$m[3];
        }
        if ($month === 0 || !checkdate($month, $day, $year)) {
            return null;
        }
        return ['y' => $year, 'm' => $month, 'd' => $day];
    }

    /**
     * Дата отправления совпадает с текущей датой в заданном поясе.
     * Пустой $timeZone — пояс АТС.
     * @param string $speach
     * @param string $timeZone
     * @return bool
     */
    public static function isToday(string $speach, string $timeZone = ''): bool
    {
        $date = self::parse($speach);
        if ($date === null) {
            return false;
        }
        if ($timeZone === '') {
            $timeZone = (string)PbxSettings::getValueByKey('PBXTimezone');
        }
        if ($timeZone === '') {
            $timeZone = date_default_timezone_get();
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($timeZone));
        return (int)$now->format('Y') === $date['y']
            && (int)$now->format('n') === $date['m']
            && (int)$now->format('j') === $date['d'];
    }
}
```

- [ ] **Step 4: Verify GREEN locally**

`php -l Lib/InboundDepartureDate.php`, then `php tests/unit/test-inbound-departure-date.php`
— all four sections pass. The `use` of `PbxSettings` does not trigger autoloading because
the local test never calls `isToday()` without a timezone.

- [ ] **Step 5: Register the test**

Add `'unit/test-inbound-departure-date.php',` to `$unitTests` in `tests/run-all.php`
after `unit/test-dialing-candidate-selector.php`.

---

### Task 2: Claim the number's row and close it without a retry

**Files:**
- Modify: `bin/ConnectorDB.php`
- Create: `tests/unit/test-inbound-start.php`
- Modify: `tests/run-all.php`

**Interfaces:**
- Produces: `ConnectorDB::EVENT_INBOUND_POLLING = 'InboundPolling'`.
- Produces: `ConnectorDB::startInboundPolling($phoneId, $phone, $linkedId, $callId, $pollingIds): array`
  — `['taskId', 'pollingId', 'params']` or `['reason']`. Exposed through IPC.
- Changes: `saveStateData()` handles the `INBOUND` flag of the event data.

- [ ] **Step 1: Write the integration test**

The test runs on the PBX (`require_once 'Globals.php'`). It uses synthetic poll ids
(`999901`, `999902`): no poll is created, so the dialplan is not reloaded and no TTS runs.
Tasks are paused (`state = 2`) or closed (`state = 1`), so nothing is dialed.

Numbers (`7999555030N`): `A` today, `B` tomorrow, `C` no `speach`, `D` today with an
earlier decision, `E` today in a task with another poll, `F` today in a closed task, `G`
today with all attempts closed, `H` today in two tasks, `I` today for the hangup case.

Tasks: `T1` paused, poll `999901`, numbers A B C D G H I; `T2` paused, poll `999902`,
numbers E H; `T3` closed, poll `999901`, number F; `T4` paused, poll `999901`, number H.
`params` of a number is `['speach' => <today>, 'speach1' => 'Тест']`, built from the PBX
timezone with the Russian month names.

Helper that returns the open row first:

```php
function inboundRow($db, string $phone, int $taskId): array
{
    $row = $db->fetchOne(
        'SELECT state, result, closeTime, attemptNumber FROM m_TaskResults WHERE phoneId = ? AND taskId = ? ORDER BY closeTime = 0 DESC, id DESC',
        [substr($phone, -10), $taskId]
    );
    return is_array($row) ? $row : [];
}
```

Sections and assertions:

1. **Claims the open row of a paused task.** `startInboundPolling('9995550301', A, $linked,
   'call-a', ['999901'])` → `taskId` equals `T1`; the row state is `InboundPolling`.
2. **Skips numbers without a match.** Close the `G` row (`result = FAIL`, `closeTime` set)
   and insert a `PolingResults` row for `D` (`questionCrmId = '0'`, `exten = '1'`). For B, C,
   D, E, F the answer has an empty `taskId`; B has reason `departure date is not today`, D has
   reason `decision already recorded`.
3. **Creates a row when all attempts are closed.** `G` → two rows, the second is
   `InboundPolling` with `closeTime = 0` and `attemptNumber = 2`.
4. **Closes the number in every matched task without a retry.** `H` → `taskId` equals `T1`;
   the `T4` row is `InboundPolling`. Insert a `PolingResults` row for `H` in `T1` with
   `questionCrmId = '-0'`, `exten = '1'`, `linkedId = $linked`. Call
   `saveStateData(EVENT_POLLING_END, H, T1, ['ID' => $linked, 'CALL_ID' => 'call-h', 'TIME' => time(),
   'INBOUND' => '1', 'MAX_ATTEMPT' => '5', 'ATTEMPT_UTIL_SIGNAL' => '1', 'TRY_INTERVAL' => '1'])`.
   Both rows (`T1`, `T4`) have `result = SUCCESS_POLLING` and a non-zero `closeTime`; no
   `H` row has `closeTime = 0`; one `m_PolingResults` row exists for `T4` with `-0`.
5. **Closes the row when the caller hangs up.** `I` → claim, then
   `saveStateData(EVENT_END_CALL, I, T1, [... 'INBOUND' => '1', 'MAX_ATTEMPT' => '5',
   'ATTEMPT_UTIL_SIGNAL' => '1'])` → `SUCCESS_POLLING`, no open `I` row.
6. **Ignores outbound events on a claimed row.** `A` is still claimed. Send
   `EVENT_CREATE_CALL_FILE` and `EVENT_END_CALL` for `A` without `INBOUND`; the state stays
   `InboundPolling`.
7. **Cleanup.** Delete the four tasks through the API, delete `m_PolingResults` rows of these
   task ids directly.

`ConnectorDB::invoke()` turns a `bool` reply into `[]`, so assert database state, not the
return value of `saveStateData`.

- [ ] **Step 2: Deploy the test and watch it fail**

Copy the test to the test PBX and run `php tests/unit/test-inbound-start.php`: the first
section fails, `startInboundPolling` is not allowed in IPC.

- [ ] **Step 3: Add the constant, the import and the IPC entry**

In `bin/ConnectorDB.php`:

```php
    public const EVENT_INBOUND_POLLING             = 'InboundPolling';
```

next to the other `EVENT_*` constants (after `EVENT_USER_CANCEL_CALLBACK`, line 61), and

```php
use Modules\ModuleAutoDialer\Lib\InboundDepartureDate;
```

with the other imports. Add `'startInboundPolling'` to `ALLOWED_IPC_METHODS` (line 144).

- [ ] **Step 4: Implement `startInboundPolling`**

Place it before `taskSignalClose()`:

```php
    /**
     * Ищет строку номера в задачах на обзвон и захватывает её для входящего вызова.
     * Подходят задачи со state 0 или 2, с опросом из $pollingIds, с датой отправления
     * в params.speach равной сегодняшней и без ранее данного ответа.
     *
     * @param $phoneId
     * @param $phone
     * @param $linkedId
     * @param $callId
     * @param $pollingIds
     * @return array ['taskId', 'pollingId', 'params'] либо ['reason']
     */
    public function startInboundPolling($phoneId, $phone, $linkedId, $callId, $pollingIds): array
    {
        $res = ['reason' => ''];
        $pollingIds = array_values(array_unique(array_filter(array_map('strval', (array)$pollingIds), 'strlen')));
        if(empty($phoneId) || empty($pollingIds)){
            $res['reason'] = 'empty phoneId or polling filter';
            return $res;
        }
        $manager = $this->di->get('modelsManager');
        $parameters = [
            'models'     => ['TaskResults' => TaskResults::class],
            // Поиск идёт по индексу phoneId и не зависит от числа задач.
            'conditions' => 'TaskResults.phoneId = :phoneId: AND Tasks.state IN ({states:array})'
                .' AND Tasks.innerNumType = :type: AND Tasks.innerNum IN ({pollingIds:array})',
            'bind'       => [
                'phoneId'    => $phoneId,
                'states'     => [Tasks::STATE_OPEN, Tasks::STATE_PAUSE],
                'type'       => Tasks::TYPE_INNER_NUM_POLLING,
                'pollingIds' => $pollingIds,
            ],
            'columns'    => [
                'id'                => 'TaskResults.id',
                'taskId'            => 'TaskResults.taskId',
                'phoneId'           => 'TaskResults.phoneId',
                'clientId'          => 'TaskResults.clientId',
                'params'            => 'TaskResults.params',
                'state'             => 'TaskResults.state',
                'linkedId'          => 'TaskResults.linkedId',
                'attemptNumber'     => 'TaskResults.attemptNumber',
                'timeCallAllow'     => 'TaskResults.timeCallAllow',
                'timeOffsetMinutes' => 'TaskResults.timeOffsetMinutes',
                'closeTime'         => 'TaskResults.closeTime',
                'taskState'         => 'Tasks.state',
                'pollingId'         => 'Tasks.innerNum',
            ],
            'joins'      => [
                'Tasks' => [0 => Tasks::class, 1 => 'Tasks.id = TaskResults.taskId', 2 => 'Tasks', 3 => 'INNER'],
            ],
            'order'      => 'TaskResults.taskId ASC, TaskResults.id ASC',
        ];
        $rows = $manager->createBuilder($parameters)->getQuery()->execute()->toArray();
        $byTask = [];
        foreach ($rows as $row) {
            $byTask[(int)$row['taskId']][] = $row;
        }
        // Открытые задачи раньше приостановленных, затем — с более ранним временем обзвона.
        uasort($byTask, static function (array $a, array $b): int {
            $sa = ((int)$a[0]['taskState'] === Tasks::STATE_OPEN) ? 0 : 1;
            $sb = ((int)$b[0]['taskState'] === Tasks::STATE_OPEN) ? 0 : 1;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            $ta = (int)min(array_column($a, 'timeCallAllow'));
            $tb = (int)min(array_column($b, 'timeCallAllow'));
            return $ta !== $tb ? $ta <=> $tb : (int)$a[0]['taskId'] <=> (int)$b[0]['taskId'];
        });

        $matched = [];
        foreach ($byTask as $taskId => $taskRows) {
            $latest = end($taskRows);
            $params = @unserialize((string)($latest['params'] ?? ''), ['allowed_classes' => false]);
            $speach = is_array($params) ? (string)($params['speach'] ?? '') : '';
            if (!InboundDepartureDate::isToday($speach)) {
                $res['reason'] = 'departure date is not today';
                continue;
            }
            $decided = PolingResults::count([
                'taskId = :taskId: AND phoneId = :phoneId: AND questionCrmId IN ({questions:array}) AND exten IN ({keys:array})',
                'bind' => ['taskId' => $taskId, 'phoneId' => $phoneId, 'questions' => ['0', '-0'], 'keys' => ['1', '0']],
            ]);
            if ($decided > 0) {
                $res['reason'] = 'decision already recorded';
                continue;
            }
            $activeCall = false;
            foreach ($taskRows as $row) {
                if ((int)$row['closeTime'] === 0 && $row['state'] !== self::EVENT_CREATE_TASK) {
                    $activeCall = true;
                }
            }
            if ($activeCall) {
                // По номеру уже идёт исходящий вызов.
                $res['reason'] = 'outbound call in progress';
                continue;
            }
            $matched[$taskId] = $taskRows;
        }
        if(empty($matched)){
            return $res;
        }

        try {
            $this->moduleDb->begin();
            foreach ($matched as $taskId => $taskRows) {
                $claimed = false;
                foreach ($taskRows as $row) {
                    if ((int)$row['closeTime'] !== 0 || $row['state'] !== self::EVENT_CREATE_TASK) {
                        continue;
                    }
                    $this->moduleDb->execute(
                        'UPDATE m_TaskResults SET state = ?, linkedId = ?, verboseCallId = ?, changeTime = ? WHERE id = ?',
                        [self::EVENT_INBOUND_POLLING, $linkedId, $callId, microtime(true), (int)$row['id']]
                    );
                    $claimed = true;
                }
                if (!$claimed) {
                    // Все попытки исчерпаны — создаём строку для входящего вызова.
                    $latest = end($taskRows);
                    $this->moduleDb->execute(
                        'INSERT INTO m_TaskResults (taskId, phoneId, phone, clientId, params, state, result, linkedId,'
                        .' verboseCallId, changeTime, closeTime, attemptNumber, timeCallAllow, timeOffsetMinutes)'
                        .' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [
                            $taskId, $phoneId, $phone, (string)$latest['clientId'], (string)$latest['params'],
                            self::EVENT_INBOUND_POLLING, '', $linkedId, $callId, microtime(true), 0,
                            max(array_column($taskRows, 'attemptNumber')) + 1, (int)$latest['timeCallAllow'],
                            $latest['timeOffsetMinutes'],
                        ]
                    );
                }
            }
            $this->moduleDb->commit();
        } catch (\Throwable $e) {
            $this->moduleDb->rollback();
            $this->logger->writeError(['action' => __FUNCTION__, 'error' => $e->getMessage()]);
            return ['reason' => 'database error'];
        }

        $primaryId = array_key_first($matched);
        $latest = end($matched[$primaryId]);
        $this->logger->writeInfo(['action' => __FUNCTION__, 'phoneId' => $phoneId, 'taskId' => $primaryId, 'tasks' => array_keys($matched)]);
        return ['taskId' => $primaryId, 'pollingId' => (string)$latest['pollingId'], 'params' => (string)$latest['params']];
    }
```

- [ ] **Step 5: Teach `saveStateData` the inbound row**

Five edits in `saveStateData()`:

a) After the `CreateTask` guard (lines 410-413), before `$taskRow->changeTime = microtime(true);`:

```php
        // Строка захвачена входящим вызовом (agi-bin/inbound-confirm.php).
        $inboundEvent = ($data['INBOUND'] ?? '') === '1';
        $isInboundRow = $taskRow->state === self::EVENT_INBOUND_POLLING;
        if($isInboundRow && !$inboundEvent){
            // Событие относится к параллельному исходящему вызову — игнорируем.
            $this->logger->writeInfo(['action' => __FUNCTION__, 'state' => 'Ignore outbound event for inbound row', 'event' => $state, 'taskId' => $taskId]);
            return true;
        }
```

b) The `EVENT_POLLING` branch (lines 429-430) keeps the inbound state:

```php
        }elseif(self::EVENT_POLLING === $state){
            if(!$isInboundRow){
                $taskRow->state = $state;
            }
```

c) The `EVENT_END_CALL` branch (line 435) — a new first case:

```php
            if($isInboundRow){
                // Входящий вызов завершился до конца опроса. Пассажир на связи — считаем дозвон.
                $taskRow->result = self::RESULT_SUCCESS_POLLING;
            }elseif($taskRow->state === self::EVENT_POLLING){
                $taskRow->result = self::RESULT_FAIL_POLLING;
```

d) The retry branch (lines 496-517). After `$attemptUntilSignal = ...` add
`$allowRetry = !$isInboundRow && !$inboundEvent;` and start the condition with it:

```php
        }elseif($allowRetry && (( ($attemptUntilSignal === 1 && !empty($taskRow->result)) || strpos($taskRow->result ?? '', self::RESULT_FAIL) === 0)
                &&  $taskRow->attemptNumber < (int)($data['MAX_ATTEMPT'] ?? 1))){
```

e) Before the final `return $result;` (line 535):

```php
        if($result && $isInboundRow && !empty($taskRow->result)){
            $this->finishInboundSiblings($taskRow);
        }
```

- [ ] **Step 6: Add `finishInboundSiblings`**

Private method after `saveStateData`:

```php
    /**
     * Закрывает строки этого же номера в остальных задачах, захваченных входящим вызовом,
     * и переносит ответы опроса под эти задачи.
     * @param TaskResults $taskRow
     * @return void
     */
    private function finishInboundSiblings(TaskResults $taskRow): void
    {
        if(empty($taskRow->linkedId)){
            return;
        }
        // Поиск по phoneId использует индекс; в состоянии InboundPolling у номера строк одного вызова.
        $siblings = TaskResults::find([
            'conditions' => 'phoneId = :phoneId: AND state = :state: AND closeTime = 0 AND id <> :id:',
            'bind' => ['phoneId' => $taskRow->phoneId, 'state' => self::EVENT_INBOUND_POLLING, 'id' => $taskRow->id],
        ]);
        $answers = null;
        foreach ($siblings as $sibling){
            if($sibling->linkedId !== $taskRow->linkedId){
                continue;
            }
            $sibling->state      = $taskRow->state;
            $sibling->result     = $taskRow->result;
            $sibling->closeTime  = $taskRow->closeTime;
            $sibling->changeTime = microtime(true);
            if(!$sibling->save()){
                continue;
            }
            if($answers === null){
                $answers = PolingResults::find([
                    'conditions' => 'phoneId = :phoneId: AND linkedId = :linkedId:',
                    'bind' => ['phoneId' => $taskRow->phoneId, 'linkedId' => $taskRow->linkedId],
                ]);
            }
            foreach ($answers as $answer){
                if((int)$answer->taskId === (int)$sibling->taskId){
                    continue;
                }
                $copy = new PolingResults();
                foreach ($answer->toArray() as $key => $value){
                    if('id' === $key){
                        continue;
                    }
                    $copy->writeAttribute($key, $value);
                }
                $copy->taskId     = $sibling->taskId;
                $copy->changeTime = microtime(true);
                $copy->save();
            }
        }
    }
```

- [ ] **Step 7: Verify GREEN on the test PBX**

`php -l bin/ConnectorDB.php`. Copy `bin/ConnectorDB.php` and the test to the test PBX, restart
the module so `ConnectorDB` reloads, run `php tests/unit/test-inbound-start.php`. Expected:
all seven sections pass.

- [ ] **Step 8: Run the regression suites**

`php tests/unit/test-api-tasks.php`, `php tests/unit/test-data-integrity.php`,
`php tests/unit/test-time-offset-selection.php`, then `php tests/run-all.php unit` on the
test PBX. Expected: no failures. Add `'unit/test-inbound-start.php',` to `$unitTests`.

---

### Task 3: AGI entry script

**Files:**
- Create: `agi-bin/inbound-confirm.php`

**Interfaces:**
- Consumes: `ConnectorDB::invoke('startInboundPolling', ...)`.
- Consumes AGI arguments: `polling=<id[,id...]>` (mandatory), `returnmode=gosub|goto`
  (default `gosub`).
- Produces channel variables `M_TASK_ID`, `M_OUT_NUMBER`, `M_PARAMS`, `M_INBOUND`,
  `M_INBOUND_RET_MODE`, `M_INBOUND_RET_CTX`, `M_INBOUND_RET_EXTEN`, `M_INBOUND_RET_PRI`.

- [ ] **Step 1: Create the script**

```php
#!/usr/bin/php
<?php
/*License header as in agi-bin/get-client-info.php*/

use MikoPBX\Core\Asterisk\AGI;
use MikoPBX\Core\System\Util;
use Modules\ModuleAutoDialer\bin\ConnectorDB;
require_once 'Globals.php';

$syslogTag = 'inbound-confirm';

/**
 * Разбирает аргументы AGI вида key=value.
 * @param array $argv
 * @return array
 */
function inboundConfirmArgs(array $argv): array
{
    $result = [];
    foreach (array_slice($argv, 1) as $arg) {
        $parts = explode('=', (string)$arg, 2);
        if (count($parts) === 2) {
            $result[trim($parts[0])] = trim($parts[1]);
        }
    }
    return $result;
}

try {
    $args = inboundConfirmArgs($argv ?? []);
    $pollingIds = array_values(array_filter(array_map('trim', explode(',', (string)($args['polling'] ?? ''))), 'strlen'));
    $agi = new AGI();
    if (empty($pollingIds)) {
        // Без списка опросов сценарий не запускаем: иначе выполнится любая задача номера.
        Util::sysLogMsg($syslogTag, 'Не задан аргумент polling=<id опроса>; вызов оставлен стандартному маршруту');
        exit(0);
    }
    $phone = preg_replace('/\D/', '', (string)($agi->request['agi_callerid'] ?? ''));
    if (strlen((string)$phone) < 5) {
        // Анонимный или служебный вызов.
        exit(0);
    }
    if (!empty($agi->get_variable('M_TASK_ID', true))) {
        // Вызов уже относится к обзвону.
        exit(0);
    }
    $phoneId  = ConnectorDB::getPhoneIndex($phone);
    $linkedId = (string)$agi->get_variable('CHANNEL(linkedid)', true);
    $callId   = (string)$agi->get_variable('CHANNEL(callid)', true);
    $context  = ConnectorDB::invoke('startInboundPolling', [$phoneId, $phone, $linkedId, $callId, $pollingIds], true, 15);
    if (empty($context['taskId'])) {
        Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': опрос не запущен (' . ($context['reason'] ?? 'no answer') . ')');
        exit(0);
    }
    $agi->set_variable('M_TASK_ID', (string)$context['taskId']);
    $agi->set_variable('M_OUT_NUMBER', (string)$phone);
    if (!empty($context['params'])) {
        $agi->set_variable('M_PARAMS', base64_encode($context['params']));
    }
    $agi->set_variable('M_INBOUND', '1');
    $agi->set_variable('M_INBOUND_RET_MODE', ($args['returnmode'] ?? 'gosub') === 'goto' ? 'goto' : 'gosub');
    // Адрес возврата для режима goto.
    $agi->set_variable('M_INBOUND_RET_CTX', (string)($agi->request['agi_context'] ?? ''));
    $agi->set_variable('M_INBOUND_RET_EXTEN', (string)($agi->request['agi_extension'] ?? ''));
    $agi->set_variable('M_INBOUND_RET_PRI', (string)((int)($agi->request['agi_priority'] ?? 0) + 1));
    $agi->set_variable('CHANNEL(hangup_handler_push)', 'dialer-inbound-hangup,s,1');
    Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': задача ' . $context['taskId'] . ', опрос ' . $context['pollingId']);
    $agi->exec('Goto', 'dialer-polling,' . $context['pollingId'] . ',1');
} catch (\Throwable $e) {
    Util::sysLogMsg($syslogTag, 'Ошибка: ' . $e->getMessage());
}
```

- [ ] **Step 2: Static check**

`php -l agi-bin/inbound-confirm.php`. The script is exercised by Task 6.

---

### Task 4: Event flag and answer prefix

**Files:**
- Modify: `agi-bin/change-state-task.php` (the `$data` array, lines 37-46)
- Modify: `agi-bin/saveResult.php` (line 29)

- [ ] **Step 1: Pass the flag with every event**

In `change-state-task.php` add to `$data`:

```php
    'INBOUND'     => $agi->get_variable('M_INBOUND',true),
```

- [ ] **Step 2: Prefix the answers of an inbound call**

In `saveResult.php` after `$result->questionCrmId = $argv[2]??'';`:

```php
// Ответы входящего вызова храним с префиксом «-»: 1С показывает их как решение пассажира.
if ((string)$agi->get_variable('M_INBOUND', true) === '1' && $result->questionCrmId !== '' && $result->questionCrmId[0] !== '-') {
    $result->questionCrmId = '-' . $result->questionCrmId;
}
```

- [ ] **Step 3: Static check**

`php -l` for both files.

---

### Task 5: Dialplan

**Files:**
- Modify: `Lib/AutoDialerConf.php`
- Create: `tests/unit/test-inbound-dialplan.php`
- Modify: `tests/run-all.php`

- [ ] **Step 1: Reset the retry counter at the poll entry**

`genPollingContexts()`, the `if($firstQAdded === false)` block (lines 204-208):

```php
                if($firstQAdded === false){
                    $conf.= "\t".'same => n,Set(RETRY_COUNTER=0)'.PHP_EOL."\t";
                    $conf.= 'same => n,Set(TIMEOUT(absolute)=120)'.PHP_EOL."\t";
                    $conf.= "same => n,Goto($context,s,1)".PHP_EOL;
                    $firstQAdded = true;
                }
                $isFirstQuestion = $firstQAdded && $question->id === $firstQuestionId;
```

Set `$firstQuestionId = $question->id;` inside the same block. The counter used to start
unset; the first question turned the unset value into 0 and then 1, which `Set(RETRY_COUNTER=0)`
keeps. The explicit value makes the new `t` line safe in question contexts that never count.

- [ ] **Step 2: Leave the poll after three plays**

In the standard question context, after `Set(RETRY_COUNTER=$[${RETRY_COUNTER} + 1])`
(line 248) and before the two "more than 3" lines:

```php
                $questionContexts[$context].= "\t".'same => n,ExecIf($[${RETRY_COUNTER} > 3 && "${M_INBOUND}x" != "x"]?Goto(dialer-inbound-return,s,1))'.PHP_EOL."\t";
```

Pass `$isFirstQuestion` as the last argument to all three calls of
`genPolingActionsContexts()` (lines 229, 234, 254) and add the parameter
`bool $isFirstQuestion = false` to the method signature (line 279).

- [ ] **Step 3: Key `2` and the timeout in the actions context**

At the start of `genPolingActionsContexts()`, before `foreach ($actions as $actionData)`:

```php
        if($isFirstQuestion){
            $hasKeyTwo = false;
            foreach ($actions as $actionData){
                if((string)$actionData->key === '2'){
                    $hasKeyTwo = true;
                    break;
                }
            }
            if(!$hasKeyTwo){
                // Клавиша «оператор» входящего вызова: возврат в стандартный маршрут.
                $conf.= 'exten => 2,1,ExecIf($["${M_INBOUND}x" == "x"]?Goto(i,1))'.PHP_EOL."\t";
                $conf.= 'same => n,Goto(dialer-inbound-return,s,1)'.PHP_EOL."\t";
            }
        }
```

Replace the `t` extension (lines 363-367):

```php
        $conf.= 'exten => t,1,ExecIf($["${M_INBOUND}x" != "x" && ${RETRY_COUNTER} >= 3]?Goto(dialer-inbound-return,s,1))'.PHP_EOL."\t";
        if ($defPress !== '') {
            $conf.= "same => n,Goto(dialer-polling-$pollingDataId-$defPress,s,1)".PHP_EOL;
        } else {
            $conf.= 'same => n,Goto(${CONTEXT},s,1)'.PHP_EOL;
        }
```

`RETRY_COUNTER` is the number of plays. After the third play a timeout goes to the route at
`t`; a third invalid input arrives at the question with the counter equal to 4 and leaves
through Step 2.

- [ ] **Step 4: Two new contexts**

In `extensionGenContexts()` between the hangup handler context (line 165) and
`$this->genPollingContexts();` (line 171):

```php
            '[dialer-inbound-return]'.PHP_EOL.
            'exten => s,1,NoOp(--- возврат в стандартный маршрут ---)'.PHP_EOL."\t".
            'same => n,Set(TIMEOUT(absolute)=0)'.PHP_EOL."\t".
            $this->getAgiActionCmd(ConnectorDB::EVENT_POLLING_END).PHP_EOL."\t".
            'same => n,ExecIf($["${M_INBOUND_RET_MODE}" == "goto"]?Goto(${M_INBOUND_RET_CTX},${M_INBOUND_RET_EXTEN},${M_INBOUND_RET_PRI}))'.PHP_EOL."\t".
            'same => n,Return()'.PHP_EOL."\t".
            'same => n,Hangup()'.PHP_EOL.PHP_EOL.

            '[dialer-inbound-hangup]'.PHP_EOL.
            'exten => s,1,NoOp()'.PHP_EOL."\t".
            $this->getAgiActionCmd(ConnectorDB::EVENT_END_CALL).PHP_EOL."\t".
            'same => n,return'.PHP_EOL.PHP_EOL.
```

The strings are single-quoted in PHP, so `${M_INBOUND_RET_MODE}` reaches Asterisk unchanged.

- [ ] **Step 5: Test the generated dialplan on the test PBX**

`tests/unit/test-inbound-dialplan.php` (`require_once 'Globals.php'`):

```php
$conf = (new AutoDialerConf())->extensionGenContexts();
assertContains('[dialer-inbound-return]', $conf, 'Return context generated');
assertContains('[dialer-inbound-hangup]', $conf, 'Hangup context generated');
assertContains('same => n,Set(RETRY_COUNTER=0)', $conf, 'Retry counter reset at poll entry');
assertContains('?Goto(dialer-inbound-return,s,1))', $conf, 'Inbound return lines present');
```

The three last assertions hold only when at least one poll with a ready first question exists
on the PBX; when none exists, print a note and assert `true`. Run after
`php -l Lib/AutoDialerConf.php` and a module reload.

---

### Task 6: End-to-end on the test PBX

**Files:**
- Create: `tests/e2e/test-inbound-polling.php`
- Modify: `tests/lib/AmiHelper.php` (`originateToContext()`), `tests/run-all.php`

No manual prerequisites beyond the standard E2E stand (`tests/README.md`). The original
idea — an inbound route plus the provider sub-context — was dropped: the test stand routes
calls from the trunk through experimental custom dialplan, and changing routing or the
shared custom dialplan for a test is too intrusive.

**How the test imitates the wiring**

AMI Originate calls the trunk (`PJSIP/SIP-1692280724/sip:SIP-1692280724@127.0.0.1:5080`),
pjsua answers, and the channel enters `[applications]` at `7770071`. Two temporary dialplan
applications reproduce the production wiring:

```
7770071: 1,Gosub(applications,7770072,1)      — the route
         n,Goto(internal,228,1)
7770072: 1,AGI(<module>/agi-bin/inbound-confirm.php, polling=<id>)
         n,return                             — the "-custom" sub-context
```

They are created and removed through the core libraries (`DialplanApplications\SaveRecordAction`,
`DeleteRecordAction`, `PBX::dialplanReload()`). `CallerID` in Originate is `Autotest <number>`.

| Case | Input | Expected |
|---|---|---|
| Confirm | AMI PlayDTMF `1` | Answer with `questionCrmId = '-1'`, `exten = '1'`; row `SUCCESS_POLLING` |
| Key `2` | AMI PlayDTMF `2` | `Return()` hands the call to `228`; row `SUCCESS_POLLING`; no answer |
| No input | none | After three plays the operator gets the call; row `SUCCESS_POLLING` |
| Hangup | pjsua hangs up after 3 s | Row `SUCCESS_POLLING` ("the passenger was reached") |
| Not today | — | The robot does not start, the row stays `CreateTask`, the operator gets the call |

Answers are filtered by phone: SQLite reuses ids of deleted tasks, and old `m_PolingResults`
rows of a removed task appear in `GET /task/{id}` of a new task with the same id.

**Result on the test PBX (2026-12-09):** 7 sections, 75 assertions, all passed.

---

### Task 7: Documentation

**Files:**
- Modify: `README.md`, `CLAUDE.md`, `tests/README.md`

- [ ] **Step 1: README**

Add `## Входящий вызов пассажира (опрос задачи)` before `## Результаты обзвона`: the wiring
snippet, the arguments, the matching rules, the keys, the result codes, the `-` prefix, and
the note that the first question text must mention key `2`.

- [ ] **Step 2: CLAUDE.md**

- Key components table: add `agi-bin/inbound-confirm.php`.
- Dialplan contexts list: add `dialer-inbound-return`, `dialer-inbound-hangup`.
- A short subsection after "Повторные попытки дозвона": an inbound row (`InboundPolling`)
  never creates a retry row and is closed with `SUCCESS_POLLING`.

- [ ] **Step 3: tests/README.md**

Describe `test-inbound-departure-date.php`, `test-inbound-start.php`,
`test-inbound-dialplan.php` and the prerequisites of `test-inbound-polling.php`.

---

### Task 8: Rollout to the client PBX

- [ ] The booking poll id is `3` (confirmed by the user).
- [ ] Copy the changed files; make `agi-bin/inbound-confirm.php` executable like the other
  scripts in `agi-bin` (`ls -l agi-bin`, `chmod +x` if needed).
- [ ] Re-enable the module so the dialplan is regenerated and the workers restart.
- [ ] `asterisk -rx "dialplan show dialer-inbound-return"` and
  `asterisk -rx "dialplan show contexts" | grep dialer-inbound` show both contexts.
- [ ] Add the custom sub-context for the provider with `polling=3`.
- [ ] Update the first question text of the booking poll in 1C.
- [ ] Call the station number from a number present in a task for today; check
  `/var/log/...` for the `inbound-confirm` syslog line, the `m_PolingResults` rows and the
  closed `m_TaskResults` row.

---

### Task 9: Commit

Only with the user's explicit permission:

```bash
git add Lib/InboundDepartureDate.php bin/ConnectorDB.php agi-bin/inbound-confirm.php \
  agi-bin/change-state-task.php agi-bin/saveResult.php Lib/AutoDialerConf.php \
  tests/unit/test-inbound-departure-date.php tests/unit/test-inbound-start.php \
  tests/unit/test-inbound-dialplan.php tests/e2e/test-inbound-polling.php \
  tests/e2e-config.php tests/run-all.php tests/README.md README.md CLAUDE.md \
  docs/superpowers
git commit -m "feat: run the passenger's task poll on an inbound call"
```
