<?php
/**
 * Проверка генерации диалплана для входящего вызова (Lib/AutoDialerConf).
 *
 * Запуск на PBX: php -f tests/unit/test-inbound-dialplan.php
 */

require_once 'Globals.php';
require_once __DIR__ . '/../lib/TestRunner.php';

use Modules\ModuleAutoDialer\Lib\AutoDialerConf;

$runner = new TestRunner('Inbound Dialplan');

$runner->run('Inbound contexts and lines are generated', function (): void {
    $conf = (new AutoDialerConf())->extensionGenContexts();
    assertContains('[dialer-inbound-return]', $conf, 'Return context generated');
    assertContains('[dialer-inbound-hangup]', $conf, 'Hangup context generated');
    assertContains('same => n,Set(RETRY_COUNTER=0)', $conf, 'Retry counter reset at poll entry');

    // Строки вопросов есть только при наличии опроса с готовым первым вопросом.
    $hasQuestion = strpos($conf, 'exten => s,1,Set(M_FILENAME=') !== false;
    if (!$hasQuestion) {
        echo "  NOTE: no poll with a ready first question on this PBX; question lines not checked\n";
        assertTrue(true, 'nothing to check');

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
});

exit($runner->exitCode());
