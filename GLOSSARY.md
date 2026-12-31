# Laravel MCP Ops

Read-only diagnostic tools an AI agent uses to debug a Laravel application in production, without the data of its users leaving it.

## Logs

**Log source**:
A log file, with its rotated copies, that the agent may read and knows only by its configured name.
_Avoid_: log, file, channel

**Roll**:
A file Caddy's own output file rolled away from a log source, named by the time of the roll, which is the time of the newest record it can hold.

**Format**:
The shape of the lines of a log source: monolog, console, caddy or combined.
_Avoid_: type, driver

**Period**:
The whole days, from a first to a last one, that a read of a log source covers; without a first day it reaches back to the oldest day.
_Avoid_: range, window

**Oldest day**:
The first day the oldest file of a log source still holds.

**Scan budget**:
How much log one read may go through before it stops early and tells how far back it got.
_Avoid_: scan limit, read limit

**Cursor**:
A token that lets a later read go on exactly where an earlier one stopped, in the same file even after a rotation renamed it.
_Avoid_: offset, page token

**Monolog record**:
One record of a monolog log source: its time and level, message, context and the stack traces of its exception and causes.
_Avoid_: log line

**Console line**:
One line of artisan output in a console log source, carrying its own time or the time of the line before it.

**Handled request**:
One request the web server answered, as an access log source records it.

**Entry**:
A record as the agent receives it: masked and cut short.
_Avoid_: record (for the returned form)

**Mask**:
A rule that replaces one kind of sensitive data in log text before it leaves the application.
_Avoid_: filter, redaction rule

## Errors and requests

**Error group**:
The entries of one error, told apart by the exception class and the first place in the application it passed through.
_Avoid_: issue

**Request group**:
The handled requests of one route and method, or of no route, split by status.

## Schedule

**Task**:
An event of the scheduler of the application.
_Avoid_: job, cron

**Run**:
One start of a task as the recorder or `schedule:run` logged it, with its result and duration once it ended; one that was killed never ends.
_Avoid_: execution

**Skip**:
A time a task was due and did not run, as the recorder logs it with its reason: a condition not met, a lock another run holds, a run on another server or a paused scheduler. No console log source holds one.
_Avoid_: missed run

**Split end**:
The end of a run that `schedule:work` wrote on a line of its own, because the next `schedule:run` had already ended the line of its start.

## Health

**Release**:
The version of the application that runs, as its deploy names it in the config; never guessed from git or files.
_Avoid_: build, commit

**Process start**:
When the package booted in the PHP process that answered a call: once per worker under Octane, which restarts a worker after a number of requests, and on every request under PHP-FPM.
_Avoid_: uptime, boot time

**Warning**:
Something in the answer of `health` that needs attention, such as a nearly full disk, named by a store, a queue, a deploy step or a driver at most; a part that could not be read carries an error instead.
_Avoid_: alert, issue

**Deploy step**:
What a deploy runs once per file and records in a table, such as the migrations.
_Avoid_: operation (one package's name for its files), task

**Pending file**:
A file of a deploy step its table does not record and the next deploy would run; not one that declines to run or runs on every deploy.
_Avoid_: missing file, failed file

## Queues

**Heartbeat**:
The time a Horizon master supervisor last reported itself alive.

**Failed job group**:
The jobs of one name in the store of Laravel that failed with the same exception class at the same first place in the application.
_Avoid_: failure, issue

## Slow queries

**Slow query**:
A query that took longer than the threshold, as the recorder logs it: a `warning` record `Slow query` with its time, connection, SQL without values, location and origin.
_Avoid_: long query

**Origin**:
What ran a slow query: a request by its method and the URI of its route, a job by its name, a command as `artisan <name>`, or nothing.
_Avoid_: source, caller

**Query group**:
The slow queries of one connection and SQL, once a list of placeholders, the rows of an insert and a run of whitespace each count as one.
_Avoid_: fingerprint, digest

## Prompts

**Prompt**:
A ready text a client offers as a command, telling the agent which of the tools the user sees to call for one question, and in what order.
_Avoid_: template, command
