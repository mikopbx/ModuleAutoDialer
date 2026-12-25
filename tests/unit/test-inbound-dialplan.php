<?php
/**
 * Проверка генерации диалплана для входящего вызова (Lib/AutoDialerConf).
 *
 * Запуск на PBX: php -f tests/unit/test-inbound-dialplan.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/DialplanChecks.php';

use Modules\ModuleAutoDialer\bin\ConnectorDB;
use Modules\ModuleAutoDialer\Lib\AutoDialerConf;

$runner = new TestRunner('Inbound Dialplan');

$runner->run('Inbound contexts and lines are generated', function (): void {
    $conf = (new AutoDialerConf())->extensionGenContexts();
    assertContains('[dialer-inbound-return]', $conf, 'Return context generated');
    assertContains('[dialer-inbound-hangup]', $conf, 'Hangup context generated');
    assertContains('same => n,Set(RETRY_COUNTER=0)', $conf, 'Retry counter reset at poll entry');

    $contexts = DialplanChecks::contexts($conf);

    // Возврат в маршрут: строка закрывается, переменные опроса снимаются с канала.
    $return = (string)($contexts['dialer-inbound-return'] ?? '');
    $closePos = strpos($return, 'change-state-task.php,' . ConnectorDB::EVENT_POLLING_END);
    $leavePos = strpos($return, 'same => n,ExecIf($["${M_INBOUND_RET_MODE}" == "goto"]');
    assertTrue($closePos !== false, 'Return context closes the row');
    assertTrue($leavePos !== false, 'Return context keeps the goto mode');
    foreach (['M_TASK_ID', 'M_INBOUND', 'M_OUT_NUMBER', 'M_PARAMS'] as $variable) {
        $pos = strpos($return, 'same => n,Set(' . $variable . '=)');
        assertTrue($pos !== false, "{$variable} is cleared on return");
        assertTrue($pos !== false && $pos > $closePos && $pos < $leavePos, "{$variable} is cleared after closing the row and before leaving the poll");
    }

    // Обработчик отбойки не запускает AGI для вызова, уже вернувшегося в маршрут.
    $hangup = (string)($contexts['dialer-inbound-hangup'] ?? '');
    $guardPos = strpos($hangup, 'same => n,ExecIf($["${M_TASK_ID}x" == "x"]?return)');
    $endCallPos = strpos($hangup, 'change-state-task.php,' . ConnectorDB::EVENT_END_CALL);
    assertTrue($guardPos !== false, 'Hangup handler skips a call returned to the route');
    assertTrue($guardPos !== false && $endCallPos !== false && $guardPos < $endCallPos, 'Hangup handler checks M_TASK_ID before the AGI');

    // Строки вопросов есть только при наличии опроса с готовым первым вопросом.
    $hasQuestion = strpos($conf, 'exten => s,1,Set(M_FILENAME=') !== false;
    if (!$hasQuestion) {
        echo "  NOTE: no poll with a ready first question on this PBX; question lines not checked\n";

        return;
    }
    assertContains('exten => 2,1,ExecIf($["${M_INBOUND}x" == "x"]?Goto(i,1))', $conf, 'Operator key injected');
    assertContains(
        'exten => t,1,ExecIf($["${M_INBOUND}x" != "x" && ${RETRY_COUNTER} >= 3]?Goto(dialer-inbound-return,s,1))',
        $conf,
        'Timeout return injected'
    );
    assertContains(
        'ExecIf($[${RETRY_COUNTER} > 3 && "${M_INBOUND}x" != "x"]?Goto(dialer-inbound-return,s,1))',
        $conf,
        'Three plays return injected'
    );

    $resets = DialplanChecks::retryCounterResets($contexts);
    if ($resets['jumps'] === 0) {
        echo "  NOTE: no poll with a jump to another question on this PBX; counter reset on jump not checked\n";

        return;
    }
    assertEq([], $resets['errors'], 'Every jump to another question resets the retry counter as required');
});

exit($runner->exitCode());
