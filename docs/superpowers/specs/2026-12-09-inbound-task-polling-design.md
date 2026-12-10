# Inbound Call Runs the Passenger's Dialing Task

## Problem

On the departure day a passenger with a reserved seat may call the station. The standard
inbound route handles the call, while the robot task created by 1C for that passenger keeps
the number pending and calls it later.

Required: if the caller's number is present in an open (state `0`) or paused (state `2`)
"booking" dialing task whose departure date is today, the inbound call runs that task's poll
for this number:

- `1` — confirm the booking, then continue to the next question of the poll (taxi);
- `0` — refuse the booking;
- `2` — return the call to the standard PBX route;
- no input after the question is played three times, or three invalid inputs — return the
  call to the standard route.

After the call the number is closed in the task: the robot does not call it again.

## Contract

### Wiring

The entry point is `agi-bin/inbound-confirm.php`, connected manually in the custom
sub-context of the provider. MikoPBX calls this sub-context with `GosubIf`, so `Return()`
hands the call back to the route:

```
[<provider-context>-custom]
exten => _X!,1,AGI(/storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/agi-bin/inbound-confirm.php, polling=<poll id>)
 same => n,return
```

- `polling=` is mandatory and is an allow-list of poll ids (`m_Tasks.innerNum`) that count as
  "booking" tasks. This is the only criterion available on the PBX: 1C stores the "Бронь"
  poll id in `МИКО_аиНастройки.ОпросБронь`, tasks "Билет" use another poll. Several ids are
  separated by an escaped comma: `polling=7\,12`.
- If the script finds nothing it exits; the route continues unchanged.
- If the script is connected differently (not through a `Gosub`), pass `returnmode=goto`:
  the return then uses the saved context, extension and priority.

### Matching row

A `m_TaskResults` row matches when all are true:

- `phoneId` equals the last 10 digits of the caller number;
- the task state is `0` or `2`; closed tasks (`1`) are ignored;
- `Tasks.innerNumType = 'polling'` and `Tasks.innerNum` is in the allow-list;
- `params.speach` holds a departure date equal to today in the PBX timezone;
- there is no earlier decision: no `m_PolingResults` row for this task and phone with
  `questionCrmId` in (`0`, `-0`) and `exten` in (`1`, `0`);
- there is no active outbound call on the number (no unclosed row in a state other than
  `CreateTask`).

Rows without `speach`, or with a date that cannot be parsed, do not match.

### Result of the call

- The poll runs on behalf of the task row: `PolingResults.taskId` and the `TaskResults` row
  belong to the task, the phone is `M_OUT_NUMBER`, `M_PARAMS` is taken from the row so
  `<speach>`, `<speach1>`, `<speach2>` placeholders work.
- Answers are stored with a `-` prefix (`-0`, `-1`). The 1C flight form shows them as the
  passenger's own decision: «Подтвержден (П)», «Отказ (П)», taxi «Подтвержден (П)».
- Any end of the call (answer, key `2`, three timeouts, three invalid inputs, hangup)
  closes the row with `SUCCESS_POLLING` and no retry row is created.
- With several matching tasks the first open one runs (otherwise the first paused one); the
  number is closed in every matched task and the answers are copied under each of them.

### Unchanged

Outbound dialing, outbound polls and the generic inbound extension routing
(`DialerExtensions` / `get-client-info.php`) keep their behavior.

## Implementation

### `agi-bin/inbound-confirm.php` (new)

1. Parse `polling=` and `returnmode=` from the arguments. Without `polling=` log an error and
   exit.
2. Take the digits of `agi_callerid`; exit if empty or shorter than 5 digits. Exit if the
   channel already has `M_TASK_ID` (a dialer call).
3. `phoneId = ConnectorDB::getPhoneIndex($phone)`.
4. `ConnectorDB::invoke('startInboundPolling', [$phoneId, $phone, $linkedId, $callId,
   $pollingIds], true, 15)`. On an empty answer exit.
5. Set channel variables and jump:

   | Variable | Value |
   |---|---|
   | `M_TASK_ID` | task id |
   | `M_OUT_NUMBER` | caller digits |
   | `M_PARAMS` | `base64_encode($row->params)` when not empty |
   | `M_INBOUND` | `1` |
   | `M_INBOUND_RET_MODE` | `gosub` (default) or `goto` |
   | `M_INBOUND_RET_CTX`, `M_INBOUND_RET_EXTEN`, `M_INBOUND_RET_PRI` | `agi_context`, `agi_extension`, `agi_priority + 1` |
   | `CHANNEL(hangup_handler_push)` | `dialer-inbound-hangup,s,1` |

6. `AGI::exec('Goto', "dialer-polling,{pollingId},1")`.

The script logs its decision (found, or the reason for "not found") through
`Util::sysLogMsg`, as the other AGI scripts do.

### `Lib/InboundDepartureDate.php` (new)

`InboundDepartureDate::parse(string $speach): ?array` returns `['y', 'm', 'd']` or `null`.
It accepts both forms:

- `9 декабря 2026 г. 20:55:00` — 1C writes `Формат(ВремяОтправления, "ДЛФ=DDT")` into
  `ПараметSpeach`; confirmed on the client's PBX (day without a leading zero, month name,
  `г.`, time with seconds);
- `09.12.2026 14:30:00`, `09.12.2026`.

The time of day is ignored for the "today" check. The client's data contains tasks for
future dates as well (for example `15 декабря 2026 г. 18:33:00`), so the date check is what
keeps them out.

Russian month names are required, English ones are accepted as well. `checkdate()` validates
the result. `InboundDepartureDate::isToday(string $speach, string $timeZone): bool` compares
the date with the current PBX date (`PBXTimezone`).

### `bin/ConnectorDB.php`

**New method `startInboundPolling($phoneId, $phone, $linkedId, $callId, $pollingIds)`**
(added to `ALLOWED_IPC_METHODS`), in a transaction:

1. Select rows by `phoneId` joined with `m_Tasks` filtered by state, `innerNumType` and the
   allow-list. The query starts from the `phoneId` index; its cost does not depend on the
   number of tasks.
2. Group rows by task and apply the matching rules (date, earlier decision, active call).
3. Rows in `CreateTask` with `closeTime = 0` get `state = InboundPolling`, `linkedId`,
   `verboseCallId`, `changeTime`.
4. A matched task without an open row gets a new row copied from its latest row with
   `attemptNumber + 1`, `state = InboundPolling`, `closeTime = 0`, `timeCallAllow = 0`.
5. Return `['taskId' => ..., 'pollingId' => Tasks.innerNum, 'params' => ...]`, or
   `['reason' => ...]`.

**New constant** `EVENT_INBOUND_POLLING = 'InboundPolling'`.

**`saveStateData()`**:

- `$inboundEvent = ($data['INBOUND'] ?? '') === '1'`,
  `$isInboundRow = $taskRow->state === EVENT_INBOUND_POLLING`.
- Events without the flag on an inbound row (the parallel outbound leg) are ignored.
- `EVENT_POLLING` keeps the `InboundPolling` state for an inbound row.
- `EVENT_POLLING_END` closes the row as today (`SUCCESS_POLLING`).
- `EVENT_END_CALL` on an open inbound row sets `SUCCESS_POLLING` instead of `FAIL_POLLING`
  ("the passenger was reached").
- The retry branch and the "other phones of the client" branch are skipped for inbound rows.
- After an inbound row is saved with a result, `finishInboundSiblings($taskRow)` closes
  every row with the same `linkedId` in `InboundPolling` and copies the call's
  `PolingResults` rows under the sibling task ids. The answers are already stored at that
  moment: `saveResult.php` and `change-state-task.php` publish to the same Beanstalk tube in
  order.

### `agi-bin/change-state-task.php`

Add `'INBOUND' => $agi->get_variable('M_INBOUND', true)` to the event data for every event.

### `agi-bin/saveResult.php`

When `M_INBOUND` is `1`, prefix a non-empty `questionCrmId` that does not start with `-`
with `-`.

### `Lib/AutoDialerConf.php`

Outbound calls have no `M_INBOUND`, so every added line is inert for them.

- **Key `2`.** For the first question of a poll, when the poll does not define this key:
  ```
  exten => 2,1,ExecIf($["${M_INBOUND}x" == "x"]?Goto(i,1))
   same => n,Goto(dialer-inbound-return,s,1)
  ```
- **Three plays.** In the question context, before the existing "more than 3 retries" check:
  ```
  same => n,ExecIf($[${RETRY_COUNTER} > 3 && "${M_INBOUND}x" != "x"]?Goto(dialer-inbound-return,s,1))
  ```
  `RETRY_COUNTER` grows on every playback, so the third invalid input or the third timeout
  leaves the poll before a fourth play.
- **Timeout.** `exten => t` gets a first priority:
  ```
  exten => t,1,ExecIf($["${M_INBOUND}x" != "x" && ${RETRY_COUNTER} >= 3]?Goto(dialer-inbound-return,s,1))
   same => n,<existing line>
  ```
- **New contexts** in `extensionGenContexts()`:
  ```
  [dialer-inbound-return]
  exten => s,1,NoOp(--- возврат в стандартный маршрут ---)
   same => n,Set(TIMEOUT(absolute)=0)
   same => n,AGI(<moduleDir>/agi-bin/change-state-task.php,EVENT_POLLING_END)
   same => n,ExecIf($["${M_INBOUND_RET_MODE}" == "goto"]?Goto(${M_INBOUND_RET_CTX},${M_INBOUND_RET_EXTEN},${M_INBOUND_RET_PRI}))
   same => n,Return()
   same => n,Hangup()

  [dialer-inbound-hangup]
  exten => s,1,NoOp()
   same => n,AGI(<moduleDir>/agi-bin/change-state-task.php,EVENT_END_CALL)
   same => n,return
  ```

## Tests

- `tests/unit/test-inbound-departure-date.php` — both `speach` forms, Russian and English
  month names, invalid and empty values.
- `tests/unit/test-inbound-start.php` — on the PBX: tasks in states 0, 1, 2; a poll in and
  out of the allow-list; `speach` for today, yesterday and an unparsable value; an earlier
  decision; a closed row (a new row is created); two tasks (the first runs, both close).
- `tests/e2e/test-inbound-polling.php` — an inbound call placed with AMI Originate into two
  temporary dialplan applications (`Gosub` → AGI → `Return` → route), created and removed by
  the test: confirm with key `1`, key `2`, three timeouts, hangup during the question, and a
  departure date that is not today. The provider sub-context itself is not exercised by the
  test; the mechanism (`Gosub` frame and `Return`) is the same.

## Rollout

1. Copy the changed files, then regenerate the dialplan (module re-enable or a dialplan
   reload) and restart the workers so `ConnectorDB` loads the new code.
2. Check `asterisk -rx "dialplan show dialer-inbound-return"`.
3. Add the custom context for the provider (System files → `extensions.conf`, append mode).
   The name is the provider context from `extensions.conf` plus `-custom`.
4. Update the first question text of the "Бронь" poll in 1C so the passenger hears about
   key `2`. The phrase is also heard in outbound calls.
5. Call the station number from a number present in a task for today.

## Known limits

- Key `2` leaves no row in the 1C poll register; the place keeps its current status and the
  operator decides manually.
- If the poll itself defines key `2`, the poll's own action runs instead of the return.
- Caller numbers shorter than 10 digits do not match task rows created by 1C.

## Client data observed on 2026-12-09

- Polls: `3` «Бронь» (crmId `000000001`), `5` «Бронь (только по такси)», `1` «Такси», and
  three service polls. Poll `3` is the booking (reserve) poll — confirmed by the user on
  2026-12-10; it is passed to the script as `polling=3`.
- The same phone can sit in two tasks with the same departure time, for example
  `9995108281` in `20000093205` and `20000093207`. This is why tasks are filtered by poll:
  without the filter both scenarios would be candidates for one call.

## To confirm

- Confirmed on the client's PBX: `speach` is `9 декабря 2026 г. 20:55:00`; the `phoneId`
  index exists (`i_m_TaskResults_phoneId`) and the selection plan is
  `SEARCH r USING INDEX i_m_TaskResults_phoneId (phoneId=?)`.
