<?php
/**
 * E2E тест: входящий вызов пассажира запускает опрос его задачи (agi-bin/inbound-confirm.php).
 *
 * Входящий вызов имитируется через AMI Originate: Asterisk звонит тестовому транку
 * SIP-1692280724 (pjsua отвечает автоматически) и передаёт канал в диалплан. Чтобы
 * воспроизвести рабочее подключение (AGI вызывается из подпрограммы и возвращает вызов
 * командой Return), тест на время прогона создаёт два приложения диалплана:
 *
 *   7770071: Gosub(applications,7770072,1) → Goto(internal,228,1)   — «маршрут»
 *   7770072: AGI(inbound-confirm.php, polling=<id>) → return        — «подконтекст -custom»
 *
 * Для сценариев «оператор», «нет ввода» и «не сегодня» вызов после возврата принимает
 * оператор 228. Достаточно обычной подготовки стенда (tests/README.md).
 *
 * Сценарии (номер в задаче — CallerID из Originate):
 * 1. Подтверждение: DTMF «1» → ответ с префиксом «-», строка SUCCESS_POLLING.
 * 2. Клавиша «2»: строка SUCCESS_POLLING, ответов нет, вызов возвращается оператору.
 * 3. Нет ввода: после трёх воспроизведений вопроса — то же, что с клавишей «2».
 * 4. Отбойка во время вопроса: строка SUCCESS_POLLING.
 * 5. Дата отправления не сегодня: робот не запускается, строка остаётся открытой,
 *    вызов уходит оператору.
 *
 * Запуск: php -f tests/e2e/test-inbound-polling.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';
require_once __DIR__ . '/../lib/PjsuaManager.php';
require_once __DIR__ . '/../lib/AmiHelper.php';

use MikoPBX\Common\Models\DialplanApplications;
use MikoPBX\Core\System\PBX;
use MikoPBX\PBXCoreREST\Lib\DialplanApplications\DeleteRecordAction;
use MikoPBX\PBXCoreREST\Lib\DialplanApplications\SaveRecordAction;

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('E2E: Inbound Polling');
$timeouts = $config['timeouts'];

$agiScript = (string)realpath(__DIR__ . '/../../agi-bin/inbound-confirm.php');
// Явный SIP URI: форма «endpoint/номер» для Originate через этот транк не проходит.
$trunkChannel = 'PJSIP/' . $config['sip_client']['username']
    . '/sip:' . $config['sip_client']['username'] . '@127.0.0.1:' . $config['sip_client']['local_port'];
$entryExt = '7770071';
$subExt = '7770072';
$pollingId = '';
$tasksToDelete = [];
$createdAppIds = [];

$months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$speach = static function (string $modifier) use ($months): string {
    $date = new DateTimeImmutable($modifier);
    return $date->format('j ') . $months[(int)$date->format('n')] . $date->format(' Y') . ' г. 12:00:00';
};

$createApp = static function (string $extension, string $name, string $logic) use (&$createdAppIds): void {
    // Расширение должно быть свободно: SaveRecord с занятым расширением перезаписал бы чужое приложение.
    $existing = DialplanApplications::findFirst("extension='{$extension}'");
    assertTrue($existing === null, "Extension {$extension} is free before setup");
    if ($existing !== null) {
        return;
    }
    $res = SaveRecordAction::main([
        'name' => $name,
        'extension' => $extension,
        'type' => 'plaintext',
        'applicationlogic' => $logic,
        'description' => 'ModuleAutoDialer autotest',
    ]);
    if (!$res->success) {
        echo '  Messages: ' . json_encode($res->messages, JSON_UNESCAPED_UNICODE) . PHP_EOL;
    }
    assertTrue($res->success, "Dialplan application {$extension} saved");
    if ($res->success) {
        $app = DialplanApplications::findFirst("extension='{$extension}'");
        if ($app !== null) {
            $createdAppIds[] = (string)$app->uniqid;
        }
    }
};

$deleteApps = static function () use (&$createdAppIds): void {
    // Удаляем только приложения, созданные этим прогоном, а не всё, что стоит на расширениях.
    $deleted = false;
    foreach ($createdAppIds as $uniqid) {
        $res = DeleteRecordAction::main($uniqid);
        assertTrue($res->success, "Dialplan application {$uniqid} deleted");
        $deleted = true;
    }
    $createdAppIds = [];
    if ($deleted) {
        PBX::dialplanReload();
    }
};

/** Ждёт появления обоих приложений в диалплане. */
$waitDialplan = static function () use ($entryExt, $subExt): void {
    $deadline = time() + 30;
    do {
        $entry = (string)shell_exec('asterisk -rx ' . escapeshellarg("dialplan show {$entryExt}@applications") . ' 2>&1');
        $sub = (string)shell_exec('asterisk -rx ' . escapeshellarg("dialplan show {$subExt}@applications") . ' 2>&1');
        if (strpos($entry, '_' . $entryExt) !== false && strpos($sub, '_' . $subExt) !== false) {
            assertTrue(true, 'Dialplan applications in dialplan');
            return;
        }
        sleep(1);
    } while (time() < $deadline);
    assertTrue(false, 'Dialplan applications in dialplan');
};

/** Регистрирует pjsua и подключается к AMI. */
$startSip = static function (array $account, string $label, int $duration, array $config): PjsuaManager {
    $sip = new PjsuaManager(array_merge($account, [
        'binary' => $config['pjsua_binary'],
        'auto_answer' => 200,
        'duration' => $duration,
    ]), $label);
    assertTrue($sip->start(), "{$label} PJSUA started");
    assertTrue($sip->waitForRegistration($config['timeouts']['registration']), "{$label} PJSUA registered");

    return $sip;
};

$stopSip = static function ($sip): void {
    if ($sip instanceof PjsuaManager) {
        $sip->stop();
    }
};

/** Строка номера в задаче и ответы опроса этого номера (остатки удалённых задач не учитываются). */
$taskOutcome = static function (string $taskId, string $phone, bool $waitClosed, int $maxWait = 30) use ($api): array {
    $answersOf = static function (array $task, string $phone): array {
        $answers = [];
        foreach ((array)($task['data']['resultsPoling'] ?? []) as $answer) {
            if (is_array($answer) && (string)($answer['phone'] ?? '') === $phone) {
                $answers[] = $answer;
            }
        }

        return $answers;
    };
    $deadline = time() + $maxWait;
    do {
        $task = $api->getTask($taskId);
        foreach ((array)($task['data']['results'] ?? []) as $row) {
            if ((string)($row['phone'] ?? '') === $phone && (!$waitClosed || (float)($row['closeTime'] ?? 0) > 0)) {
                return ['row' => $row, 'answers' => $answersOf($task, $phone)];
            }
        }
        if (!$waitClosed) {
            break;
        }
        sleep(2);
    } while (time() < $deadline);

    return ['row' => [], 'answers' => $answersOf($api->getTask($taskId), $phone)];
};

/**
 * Один прогон: задача на паузе, вызов через Originate в «маршрут», действия во время вызова.
 */
$runCase = function (string $name, string $phone, string $speach, callable $duringCall, bool $operatorNeeded, bool $waitClosed = true) use ($config, $api, $trunkChannel, $entryExt, $startSip, $stopSip, $taskOutcome, &$pollingId, &$tasksToDelete): array {
    $outcome = ['placed' => false, 'row' => [], 'answers' => []];
    $ami = null;
    $client = null;
    $operator = null;
    try {
        $response = $api->createTask([
            'crmId' => $config['test_crm_prefix'] . 'inbound-' . $name . '-' . time(),
            'name' => 'Inbound ' . $name,
            'state' => 2, // пауза: воркер не обзванивает, входящий вызов захватывает строку
            'innerNum' => $pollingId,
            'innerNumType' => 'polling',
            'maxCountChannels' => 1,
            'numbers' => [
                ['number' => $phone, 'params' => ['speach' => $speach]],
            ],
        ]);
        $taskId = (string)($response['data']['id'] ?? '');
        $tasksToDelete[] = $taskId;
        assertNotEmpty($taskId, 'task created');
        if ($taskId === '') {
            return $outcome;
        }

        if ($operatorNeeded) {
            $operator = $startSip($config['sip_operator'], 'operator', 60, $config);
        }
        $client = $startSip($config['sip_client'], 'client', 120, $config);
        $ami = new AmiHelper();
        assertTrue($ami->connect(), 'AMI connected');
        $ami->qualifyEndpoint($config['sip_client']['username']);

        $outcome['placed'] = $ami->originateToContext($trunkChannel, 'applications', $entryExt, $phone);
        assertTrue($outcome['placed'], 'call originated');
        if (!$outcome['placed']) {
            return $outcome;
        }
        assertTrue($client->waitForIncomingCall($config['timeouts']['call_start']), 'call answered');

        $duringCall($ami, $client, $operator);
        $client->waitForHangup($config['timeouts']['call_complete']);
        $outcome = array_merge($outcome, $taskOutcome($taskId, $phone, $waitClosed));
    } finally {
        $stopSip($client);
        $stopSip($operator);
        if ($ami instanceof AmiHelper) {
            $ami->disconnect();
        }
    }

    return $outcome;
};

$runner->run('Prepare polling and dialplan', function () use ($api, $config, $createApp, $deleteApps, $waitDialplan, $agiScript, $entryExt, $subExt, &$pollingId): void {
    $pollingId = $api->createTestPolling($config['test_crm_prefix'] . 'inbound-poll-' . time());
    assertNotEmpty($pollingId, 'Test polling created');
    if ($pollingId === '') {
        return;
    }
    // Контекст первого вопроса появляется только при успешном TTS.
    assertTrue((new AmiHelper())->waitForDialplanExtension("dialer-polling-{$pollingId}-1", 's'), 'Polling question context in dialplan');
    assertTrue((new AmiHelper())->waitForDialplanExtension('dialer-inbound-return', 's'), 'Inbound return context in dialplan');

    $createApp($entryExt, 'Autotest inbound entry', "1,Gosub(applications,{$subExt},1)\nn,Goto(internal,{$config['operator_exten']},1)");
    $createApp($subExt, 'Autotest inbound AGI', "1,AGI({$agiScript}, polling={$pollingId})\nn,return");
    PBX::dialplanReload();
    $waitDialplan();
});

$runner->run('Confirm: DTMF 1 stores the answer with a dash and closes the row', function () use ($runCase, $config, $speach): void {
    $outcome = $runCase('confirm', '79995550901', $speach('today'), static function ($ami, $client) use ($config): void {
        assertTrue($ami->waitAndSendDtmf('PJSIP/SIP-1692280724-', '1', 40, $config['timeouts']['dtmf_delay']), 'DTMF 1 sent');
    }, false);
    assertNotEmpty($outcome['row'], 'row closed');
    assertEq('SUCCESS_POLLING', (string)($outcome['row']['result'] ?? ''), 'poll finished');
    assertEq(1, count($outcome['answers']), 'one answer stored');
    assertEq('-1', (string)($outcome['answers'][0]['questionCrmId'] ?? ''), 'answer has the inbound prefix');
    assertEq('1', (string)($outcome['answers'][0]['exten'] ?? ''), 'pressed key stored');
    assertEq('79995550901', (string)($outcome['answers'][0]['phone'] ?? ''), 'caller number stored');
});

$runner->run('Key 2 returns the call to the route and closes the row', function () use ($runCase, $config, $speach, $timeouts): void {
    $outcome = $runCase('operator', '79995550902', $speach('today'), static function ($ami, $client, $operator) use ($config, $timeouts): void {
        assertTrue($ami->waitAndSendDtmf('PJSIP/SIP-1692280724-', '2', 40, $config['timeouts']['dtmf_delay']), 'DTMF 2 sent');
        assertTrue($operator->waitForIncomingCall($timeouts['call_start']), 'operator got the call after the return');
        $operator->hangup();
    }, true);
    assertNotEmpty($outcome['row'], 'row closed');
    assertEq('SUCCESS_POLLING', (string)($outcome['row']['result'] ?? ''), 'number is not dialed again');
    assertEq(0, count($outcome['answers']), 'no poll answer stored');
});

$runner->run('No input: three plays return the call to the operator', function () use ($runCase, $speach, $timeouts): void {
    $outcome = $runCase('noinput', '79995550903', $speach('today'), static function ($ami, $client, $operator) use ($timeouts): void {
        assertTrue($operator->waitForIncomingCall($timeouts['poll_max_wait']), 'operator got the call after three plays');
        $operator->hangup();
    }, true);
    assertNotEmpty($outcome['row'], 'row closed');
    assertEq('SUCCESS_POLLING', (string)($outcome['row']['result'] ?? ''), 'number is not dialed again');
    assertEq(0, count($outcome['answers']), 'no poll answer stored');
});

$runner->run('Hangup during the question closes the row', function () use ($runCase, $speach, $timeouts): void {
    $outcome = $runCase('hangup', '79995550904', $speach('today'), static function ($ami, $client): void {
        sleep(3);
        $client->hangup();
    }, false);
    assertNotEmpty($outcome['row'], 'row closed');
    assertEq('SUCCESS_POLLING', (string)($outcome['row']['result'] ?? ''), 'hangup counts as a reached passenger');
    assertEq(0, count($outcome['answers']), 'no poll answer stored');
});

$runner->run('Not today: the robot does not start and the row stays open', function () use ($runCase, $speach, $timeouts): void {
    $outcome = $runCase('tomorrow', '79995550905', $speach('+1 day'), static function ($ami, $client, $operator) use ($timeouts): void {
        assertTrue($operator->waitForIncomingCall($timeouts['call_start']), 'operator got the call by the standard route');
        $operator->hangup();
    }, true, false);
    assertNotEmpty($outcome['row'], 'row found');
    assertEq(0.0, (float)($outcome['row']['closeTime'] ?? -1), 'row stays open');
    assertEq('CreateTask', (string)($outcome['row']['state'] ?? ''), 'row not claimed');
    assertTrue(empty($outcome['row']['result']), 'no result written');
    assertEq(0, count($outcome['answers']), 'no poll answer stored');
});

$runner->run('Cleanup', function () use ($api, $deleteApps, &$pollingId, &$tasksToDelete): void {
    foreach (array_filter(array_unique($tasksToDelete)) as $taskId) {
        $response = $api->deleteTask($taskId);
        assertTrue($response['result'] ?? false, "Task {$taskId} deleted");
    }
    if ($pollingId !== '') {
        $response = $api->deletePolling($pollingId);
        assertTrue($response['result'] ?? false, 'Polling deleted');
    }
    $deleteApps();
});

exit($runner->exitCode());
