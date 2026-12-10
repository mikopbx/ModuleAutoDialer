<?php
/**
 * Интеграционный тест: захват строки задачи для входящего вызова (agi-bin/inbound-confirm.php).
 *
 * Запуск на PBX: php -f tests/unit/test-inbound-start.php
 *
 * Опросы не создаются: используются несуществующие id (999901, 999902), поэтому диалплан
 * не перегенерируется. Задачи на паузе или закрыты — воркер ничего не обзванивает.
 *
 * Последние шаги проверяют возврат в работу строк, захваченных и оставшихся открытыми
 * после потери событий (ConnectorDB::resetStuckInbound): строки искусственно старятся
 * в базе, сброс запускается через getSliceTask().
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';

use MikoPBX\Common\Models\PbxSettings;
use Modules\ModuleAutoDialer\bin\ConnectorDB;
use Modules\ModuleAutoDialer\Models\PolingResults;
use Modules\ModuleAutoDialer\Models\TaskResults;

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('Inbound Start');
$db = (new TaskResults())->getWriteConnection();

$bookingPoll = '999901';
$otherPoll = '999902';
$crmPrefix = $config['test_crm_prefix'] . 'inbound-' . str_replace('.', '', (string)microtime(true)) . '-';
$linked = 'inbound-test-' . time();
$taskIds = [];
$phones = [
    'A' => '79995550301', // сегодня
    'B' => '79995550302', // завтра
    'C' => '79995550303', // без speach
    'D' => '79995550304', // сегодня, ответ уже дан
    'E' => '79995550305', // сегодня, другой опрос
    'F' => '79995550306', // сегодня, закрытая задача
    'G' => '79995550307', // сегодня, попытки исчерпаны
    'H' => '79995550308', // сегодня, две задачи
    'I' => '79995550309', // сегодня, отбойка без ответа
    'J' => '79995550310', // сегодня, две задачи, зависшие строки
];

$months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$timezone = new DateTimeZone((string)PbxSettings::getValueByKey('PBXTimezone'));
$now = new DateTimeImmutable('now', $timezone);
$speach = static function (DateTimeImmutable $date) use ($months): string {
    return $date->format('j ') . $months[(int)$date->format('n')] . $date->format(' Y') . ' г. 12:00:00';
};
$today = $speach($now);
$tomorrow = $speach($now->modify('+1 day'));
$phoneId = static function (string $phone): string {
    return substr($phone, -10);
};

/**
 * Строка запроса (во второй версии сигнатуры Phalcon вторым аргументом идёт режим выборки).
 */
function inboundFetchOne($db, string $sql, array $binds): array
{
    $row = $db->fetchOne($sql, \Phalcon\Db\Enum::FETCH_ASSOC, $binds);

    return is_array($row) ? $row : [];
}

/**
 * Все строки запроса.
 */
function inboundFetchAll($db, string $sql, array $binds): array
{
    $rows = $db->fetchAll($sql, \Phalcon\Db\Enum::FETCH_ASSOC, $binds);

    return is_array($rows) ? $rows : [];
}

/**
 * Строка номера в задаче; открытая строка возвращается первой.
 */
function inboundRow($db, string $phone, $taskId): array
{
    return inboundFetchOne(
        $db,
        'SELECT state, result, closeTime, attemptNumber FROM m_TaskResults WHERE phoneId = ? AND taskId = ? ORDER BY closeTime = 0 DESC, id DESC',
        [substr($phone, -10), $taskId]
    );
}

/**
 * Запись результата опроса.
 */
function inboundAnswer($taskId, string $phone, string $questionCrmId, string $linkedId): void
{
    $answer = new PolingResults();
    $answer->taskId = (int)$taskId;
    $answer->pollingId = '999901';
    $answer->questionCrmId = $questionCrmId;
    $answer->phoneId = substr($phone, -10);
    $answer->phone = $phone;
    $answer->result = '1';
    $answer->exten = '1';
    $answer->linkedId = $linkedId;
    $answer->changeTime = microtime(true);
    $answer->save();
}

$runner->run('Prepare tasks', function () use ($api, $crmPrefix, $bookingPoll, $otherPoll, $today, $tomorrow, $phones, &$taskIds): void {
    $number = static function (string $phone, string $speach = ''): array {
        if ($speach === '') {
            return ['number' => $phone];
        }

        return ['number' => $phone, 'params' => ['speach' => $speach, 'speach1' => 'Тест']];
    };
    $make = static function (string $name, int $state, string $polling, array $numbers) use ($api, $crmPrefix): string {
        $response = $api->createTask([
            'crmId' => $crmPrefix . $name,
            'name' => 'Inbound ' . $name,
            'state' => $state,
            'innerNum' => $polling,
            'innerNumType' => 'polling',
            'maxCountChannels' => 1,
            'numbers' => $numbers,
        ]);
        if (!($response['result'] ?? false)) {
            echo '  API response: ' . json_encode($response, JSON_UNESCAPED_UNICODE) . PHP_EOL;
        }

        return (string)($response['data']['id'] ?? '');
    };
    // Задачи на паузе, чтобы воркер не начал обзвон.
    $taskIds['T1'] = $make('main', 2, $bookingPoll, [
        $number($phones['A'], $today),
        $number($phones['B'], $tomorrow),
        $number($phones['C']),
        $number($phones['D'], $today),
        $number($phones['G'], $today),
        $number($phones['H'], $today),
        $number($phones['I'], $today),
        $number($phones['J'], $today),
    ]);
    $taskIds['T2'] = $make('other', 2, $otherPoll, [
        $number($phones['E'], $today),
        $number($phones['H'], $today),
    ]);
    $taskIds['T3'] = $make('closed', 1, $bookingPoll, [$number($phones['F'], $today)]);
    $taskIds['T4'] = $make('second', 2, $bookingPoll, [$number($phones['H'], $today)]);
    $taskIds['T5'] = $make('stuck', 2, $bookingPoll, [$number($phones['J'], $today)]);
    foreach ($taskIds as $name => $id) {
        assertNotEmpty($id, "Task {$name} created");
    }
});

$runner->run('Claims the open row of a paused booking task', function () use ($db, $taskIds, $phones, $linked, $phoneId, $bookingPoll): void {
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones['A']), $phones['A'], $linked, 'call-a', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T1'], (int)($res['taskId'] ?? 0), 'Task T1 selected');
    assertEq($bookingPoll, (string)($res['pollingId'] ?? ''), 'Poll of the task returned');
    assertNotEmpty($res['params'] ?? '', 'Row params returned');
    $row = inboundRow($db, $phones['A'], $taskIds['T1']);
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, $row['state'] ?? '', 'Row claimed');
    assertEq(0, (int)($row['closeTime'] ?? -1), 'Row stays open');
});

$runner->run('Skips numbers without a match', function () use ($db, $taskIds, $phones, $phoneId, $bookingPoll): void {
    // У G все попытки закрыты, у D ответ уже дан.
    $db->execute(
        'UPDATE m_TaskResults SET result = ?, closeTime = ? WHERE phoneId = ? AND taskId = ?',
        ['FAIL', time(), $phoneId($phones['G']), $taskIds['T1']]
    );
    inboundAnswer($taskIds['T1'], $phones['D'], '0', 'old-call');

    $reasons = [];
    foreach (['B', 'C', 'D', 'E', 'F'] as $name) {
        $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones[$name]), $phones[$name], 'linked-' . $name, 'call', [$bookingPoll]], true, 15);
        assertEq('', (string)($res['taskId'] ?? ''), "Number {$name} is not claimed");
        $reasons[$name] = (string)($res['reason'] ?? '');
    }
    assertEq('departure date is not today', $reasons['B'], 'Tomorrow gives the date reason');
    assertEq('decision already recorded', $reasons['D'], 'Earlier decision gives the decision reason');
    $rowsG = inboundFetchOne(
        $db,
        'SELECT COUNT(*) AS cnt FROM m_TaskResults WHERE phoneId = ? AND taskId = ?',
        [$phoneId($phones['G']), $taskIds['T1']]
    );
    assertEq(1, (int)($rowsG['cnt'] ?? 0), 'No new row for G until it is claimed');
    assertEq('CreateTask', inboundRow($db, $phones['E'], $taskIds['T2'])['state'] ?? '', 'Row of another poll untouched');
});

$runner->run('Creates a row when all attempts are closed', function () use ($db, $taskIds, $phones, $phoneId, $bookingPoll): void {
    // У прежней строки время обзвона в будущем: у новой должно быть нулевое.
    $db->execute(
        'UPDATE m_TaskResults SET timeCallAllow = ? WHERE phoneId = ? AND taskId = ?',
        [time() + 3600, $phoneId($phones['G']), $taskIds['T1']]
    );
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones['G']), $phones['G'], 'linked-g', 'call-g', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T1'], (int)($res['taskId'] ?? 0), 'Task T1 selected');
    $rows = inboundFetchAll(
        $db,
        'SELECT state, result, closeTime, attemptNumber, timeCallAllow FROM m_TaskResults WHERE phoneId = ? AND taskId = ? ORDER BY id',
        [$phoneId($phones['G']), $taskIds['T1']]
    );
    assertEq(2, count($rows), 'Second row created');
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, $rows[1]['state'] ?? '', 'New row is claimed');
    assertEq(0, (int)($rows[1]['closeTime'] ?? -1), 'New row is open');
    assertEq(2, (int)($rows[1]['attemptNumber'] ?? 0), 'Attempt number grows');
    assertEq(0, (int)($rows[1]['timeCallAllow'] ?? -1), 'New row is not scheduled for dialing');
});

$runner->run('Closes the number in every matched task without a retry', function () use ($db, $taskIds, $phones, $linked, $phoneId, $bookingPoll): void {
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones['H']), $phones['H'], $linked, 'call-h', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T1'], (int)($res['taskId'] ?? 0), 'First task runs the poll');
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, inboundRow($db, $phones['H'], $taskIds['T4'])['state'] ?? '', 'Row in the second task claimed');

    inboundAnswer($taskIds['T1'], $phones['H'], '-0', $linked);
    ConnectorDB::invoke('saveStateData', [ConnectorDB::EVENT_POLLING_END, $phones['H'], $taskIds['T1'], [
        'ID'                => $linked,
        'CALL_ID'           => 'call-h',
        'TIME'              => time(),
        'INBOUND'           => '1',
        'MAX_ATTEMPT'       => '5',
        'ATTEMPT_UTIL_SIGNAL' => '1',
        'TRY_INTERVAL'      => '1',
    ]], true, 15);

    foreach (['T1', 'T4'] as $name) {
        $row = inboundRow($db, $phones['H'], $taskIds[$name]);
        assertEq(ConnectorDB::RESULT_SUCCESS_POLLING, $row['result'] ?? '', "Row closed in {$name}");
        assertTrue((int)($row['closeTime'] ?? 0) > 0, "closeTime set in {$name}");
    }
    // Открытой остаётся только строка H в задаче с другим опросом (T2).
    $open = inboundFetchOne(
        $db,
        'SELECT COUNT(*) AS cnt FROM m_TaskResults WHERE phoneId = ? AND closeTime = 0 AND taskId IN (?, ?)',
        [$phoneId($phones['H']), $taskIds['T1'], $taskIds['T4']]
    );
    assertEq(0, (int)($open['cnt'] ?? -1), 'No retry row created');
    $copy = inboundFetchOne(
        $db,
        'SELECT COUNT(*) AS cnt FROM m_PolingResults WHERE phoneId = ? AND taskId = ? AND questionCrmId = ?',
        [$phoneId($phones['H']), $taskIds['T4'], '-0']
    );
    assertEq(1, (int)($copy['cnt'] ?? 0), 'Answer copied under the second task');
});

$runner->run('Closes the row when the caller hangs up', function () use ($db, $taskIds, $phones, $phoneId, $bookingPoll): void {
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones['I']), $phones['I'], 'linked-i', 'call-i', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T1'], (int)($res['taskId'] ?? 0), 'Task T1 selected');
    ConnectorDB::invoke('saveStateData', [ConnectorDB::EVENT_END_CALL, $phones['I'], $taskIds['T1'], [
        'ID'                => 'linked-i',
        'CALL_ID'           => 'call-i',
        'TIME'              => time(),
        'INBOUND'           => '1',
        'MAX_ATTEMPT'       => '5',
        'ATTEMPT_UTIL_SIGNAL' => '1',
        'TECH_CAUSE'        => '',
        'ATS_CAUSE'         => '',
    ]], true, 15);
    $row = inboundRow($db, $phones['I'], $taskIds['T1']);
    assertEq(ConnectorDB::RESULT_SUCCESS_POLLING, $row['result'] ?? '', 'Hangup counts as a reached passenger');
    assertTrue((int)($row['closeTime'] ?? 0) > 0, 'Row closed');
    $open = inboundFetchOne($db, 'SELECT COUNT(*) AS cnt FROM m_TaskResults WHERE phoneId = ? AND closeTime = 0', [$phoneId($phones['I'])]);
    assertEq(0, (int)($open['cnt'] ?? -1), 'No retry row created');
});

$runner->run('Ignores outbound events on a claimed row', function () use ($db, $taskIds, $phones): void {
    // Строка A остаётся захваченной с первого шага.
    ConnectorDB::invoke('saveStateData', [ConnectorDB::EVENT_CREATE_CALL_FILE, $phones['A'], $taskIds['T1'], ['filename' => 'test.call', 'TIME' => time()]], true, 15);
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, inboundRow($db, $phones['A'], $taskIds['T1'])['state'] ?? '', 'CreateCallFile ignored');
    ConnectorDB::invoke('saveStateData', [ConnectorDB::EVENT_END_CALL, $phones['A'], $taskIds['T1'], [
        'ID' => 'outbound-link', 'TIME' => time(), 'DIALSTATUS' => '', 'IS_CALLBACK' => '', 'TECH_CAUSE' => '', 'ATS_CAUSE' => '',
    ]], true, 15);
    $row = inboundRow($db, $phones['A'], $taskIds['T1']);
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, $row['state'] ?? '', 'Outbound hangup ignored');
    assertEq(0, (int)($row['closeTime'] ?? -1), 'Row still open');
});

$runner->run('Closes other phones of the client in every sibling task', function () use ($db, $api, $crmPrefix, $bookingPoll, $today, &$taskIds): void {
    $passenger = '79995550311';
    $other     = '79995550312';
    $client    = 'inbound-client-' . time();
    $num = static function (string $phone) use ($today, $client): array {
        return ['number' => $phone, 'clientId' => $client, 'params' => ['speach' => $today]];
    };
    $make = static function (string $name) use ($api, $crmPrefix, $bookingPoll, $num, $passenger, $other): string {
        $response = $api->createTask([
            'crmId' => $crmPrefix . $name,
            'name' => 'Inbound ' . $name,
            'state' => 2,
            'innerNum' => $bookingPoll,
            'innerNumType' => 'polling',
            'maxCountChannels' => 1,
            'numbers' => [$num($passenger), $num($other)],
        ]);

        return (string)($response['data']['id'] ?? '');
    };
    $taskIds['T6'] = $make('cli-a');
    $taskIds['T7'] = $make('cli-b');
    assertNotEmpty($taskIds['T6'], 'Task T6 created');
    assertNotEmpty($taskIds['T7'], 'Task T7 created');

    $phoneId = substr($passenger, -10);
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId, $passenger, 'link-cli', 'call-cli', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T6'], (int)($res['taskId'] ?? 0), 'Task T6 selected');
    inboundAnswer($taskIds['T6'], $passenger, '-0', 'link-cli');
    ConnectorDB::invoke('saveStateData', [ConnectorDB::EVENT_POLLING_END, $passenger, $taskIds['T6'], [
        'ID' => 'link-cli', 'CALL_ID' => 'call-cli', 'TIME' => time(), 'INBOUND' => '1',
    ]], true, 15);

    foreach (['T6', 'T7'] as $name) {
        assertEq(ConnectorDB::RESULT_SUCCESS_POLLING, inboundRow($db, $passenger, $taskIds[$name])['result'] ?? '', "Passenger closed in {$name}");
        assertEq(ConnectorDB::RESULT_SUCCESS_ANOTHER_PHONE, inboundRow($db, $other, $taskIds[$name])['result'] ?? '', "Other client phone closed in {$name}");
    }
    $copy = inboundFetchOne(
        $db,
        'SELECT COUNT(*) AS cnt FROM m_PolingResults WHERE phoneId = ? AND taskId = ? AND questionCrmId = ?',
        [$phoneId, $taskIds['T7'], '-0']
    );
    assertEq(1, (int)($copy['cnt'] ?? 0), 'Answer copied under the sibling task');
});

$ageRow = static function (string $phone, array $taskList) use ($db, $phoneId): void {
    // Стареем открытые строки номера за предел таймаута страховки (900 секунд).
    $db->execute(
        'UPDATE m_TaskResults SET changeTime = ? WHERE phoneId = ? AND taskId IN (' . implode(',', array_fill(0, count($taskList), '?')) . ') AND closeTime = 0',
        array_merge([time() - 1000, $phoneId($phone)], array_map('strval', array_values($taskList)))
    );
};

$ageAnswers = static function (string $phone) use ($db, $phoneId): void {
    // Ответы вызова тоже стареем: свежий ответ означает, что вызов ещё идёт, и страховка его не трогает.
    $db->execute(
        'UPDATE m_PolingResults SET changeTime = ? WHERE phoneId = ?',
        [time() - 1000, $phoneId($phone)]
    );
};

$runner->run('Returns a stuck claimed row without answers to the dialing queue', function () use ($db, $taskIds, $phones, $ageRow): void {
    // Строка A остаётся захваченной с первого шага: событие отбойки потеряно, ответов нет.
    $ageRow($phones['A'], [$taskIds['T1']]);
    // resetStuckCallFiles() выполняется внутри getSliceTask().
    ConnectorDB::invoke('getSliceTask', [], true, 15);
    $row = inboundRow($db, $phones['A'], $taskIds['T1']);
    assertEq(ConnectorDB::EVENT_CREATE_TASK, $row['state'] ?? '', 'Stuck row is back in the dialing queue');
    assertEq(0, (int)($row['closeTime'] ?? -1), 'Row stays open');
    assertTrue(empty($row['result']), 'No result: the passenger was not polled');
});

$runner->run('Keeps a fresh claimed row and closes a stuck row with answers', function () use ($db, $taskIds, $phones, $phoneId, $bookingPoll, $ageRow, $ageAnswers): void {
    // J только что захвачен — его строки не зависшие.
    $res = ConnectorDB::invoke('startInboundPolling', [$phoneId($phones['J']), $phones['J'], 'link-j', 'call-j', [$bookingPoll]], true, 15);
    assertEq((int)$taskIds['T1'], (int)($res['taskId'] ?? 0), 'Task T1 selected for J');
    assertEq(ConnectorDB::EVENT_INBOUND_POLLING, inboundRow($db, $phones['J'], $taskIds['T5'])['state'] ?? '', 'Row in the second task claimed');

    // У G вторая строка захвачена на шаге «Creates a row»; ответ опроса записан.
    inboundAnswer($taskIds['T1'], $phones['G'], '-0', 'linked-g');
    $ageRow($phones['G'], [$taskIds['T1']]);
    $ageAnswers($phones['G']);
    ConnectorDB::invoke('getSliceTask', [], true, 15);

    $row = inboundRow($db, $phones['G'], $taskIds['T1']);
    assertEq(ConnectorDB::RESULT_SUCCESS_POLLING, $row['result'] ?? '', 'Stuck row with an answer is closed');
    assertTrue((int)($row['closeTime'] ?? 0) > 0, 'closeTime set');
    foreach (['T1', 'T5'] as $name) {
        assertEq(ConnectorDB::EVENT_INBOUND_POLLING, inboundRow($db, $phones['J'], $taskIds[$name])['state'] ?? '', "Fresh row in {$name} is not touched");
    }
});

$runner->run('Closes stuck rows of one call in every task and copies the answers', function () use ($db, $taskIds, $phones, $ageRow, $ageAnswers): void {
    // Ответ записан под второй задачей (T5), а первой в выборке идёт строка T1 — проверяем,
    // что ответы попадут и под задачу обрабатываемой строки, а не только под владельца.
    inboundAnswer($taskIds['T5'], $phones['J'], '-0', 'link-j');
    $ageRow($phones['J'], [$taskIds['T1'], $taskIds['T5']]);
    $ageAnswers($phones['J']);
    ConnectorDB::invoke('getSliceTask', [], true, 15);
    foreach (['T1', 'T5'] as $name) {
        $row = inboundRow($db, $phones['J'], $taskIds[$name]);
        assertEq(ConnectorDB::RESULT_SUCCESS_POLLING, $row['result'] ?? '', "Stuck row closed in {$name}");
        assertTrue((int)($row['closeTime'] ?? 0) > 0, "closeTime set in {$name}");
        $copy = inboundFetchOne(
            $db,
            'SELECT COUNT(*) AS cnt FROM m_PolingResults WHERE phoneId = ? AND taskId = ? AND questionCrmId = ?',
            [substr($phones['J'], -10), $taskIds[$name], '-0']
        );
        assertEq(1, (int)($copy['cnt'] ?? 0), "Answer present under {$name}");
    }
});

$runner->run('Cleanup', function () use ($api, $db, $taskIds): void {
    $ids = array_values(array_filter(array_map('strval', $taskIds), 'strlen'));
    if (!empty($ids)) {
        PolingResults::find(['taskId IN ({ids:array})', 'bind' => ['ids' => $ids]])->delete();
    }
    foreach ($ids as $id) {
        $response = $api->deleteTask($id);
        assertTrue($response['result'] ?? false, "Task {$id} deleted");
    }
});

exit($runner->exitCode());
