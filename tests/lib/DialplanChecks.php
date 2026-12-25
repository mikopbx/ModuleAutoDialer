<?php
/**
 * Проверки сгенерированного диалплана опросов.
 */
class DialplanChecks
{
    /**
     * Контексты диалплана: имя => текст с отступами, свёрнутыми в один пробел.
     */
    public static function contexts(string $conf): array
    {
        $result = [];
        if (!preg_match_all('/^\[([^\]]+)\]\R(.*?)(?=^\[|\z)/ms', $conf, $matches, PREG_SET_ORDER)) {
            return $result;
        }
        foreach ($matches as $match) {
            $result[$match[1]] = trim((string)preg_replace('/\s+/', ' ', $match[2]));
        }

        return $result;
    }

    /**
     * Сброс RETRY_COUNTER перед переходом к другому вопросу.
     *
     * По клавише счётчик сбрасывается для любого вызова. Без нажатия (exten t, вопрос без текста) —
     * только для входящего: у исходящего общий счётчик ограничивает опрос молчащего абонента.
     *
     * @return array ['jumps' => число переходов, 'errors' => описания неверных переходов]
     */
    public static function retryCounterResets(array $contexts): array
    {
        $inboundOnly = 'same => n,ExecIf($["${M_INBOUND}x" != "x"]?Set(RETRY_COUNTER=0))';
        $always = 'same => n,Set(RETRY_COUNTER=0)';
        $jumps = 0;
        $errors = [];
        foreach ($contexts as $name => $text) {
            if (strncmp((string)$name, 'dialer-polling-', 15) !== 0) {
                continue;
            }
            $autoPress = strncmp($text, 'exten => s,1,Goto(', 18) === 0;
            foreach (preg_split('/(?=exten => )/', $text, -1, PREG_SPLIT_NO_EMPTY) as $block) {
                if (preg_match('/^exten => ([^,]+),/', $block, $m) !== 1 || $m[1] === 's') {
                    continue;
                }
                $pos = strpos($block, ' same => n,Goto(dialer-polling-');
                if ($pos === false) {
                    continue;
                }
                $jumps++;
                $expected = ($autoPress || $m[1] === 't') ? $inboundOnly : $always;
                if (substr(substr($block, 0, $pos), -strlen($expected)) !== $expected) {
                    $errors[] = "{$name}, exten {$m[1]}";
                }
            }
        }

        return ['jumps' => $jumps, 'errors' => $errors];
    }
}
