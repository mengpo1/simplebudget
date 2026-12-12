<?php

namespace Tests\Concerns;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * Two processes and two database connections, for what one connection alone cannot show: who waits for whom,
 * who is given up, and what was committed. Everything such a test writes is committed for real: it runs
 * without any testing trait, on the dedicated test database, which it empties before and after.
 */
trait RunsAnotherProcess
{
    /**
     * Starts a second process that does this work on a connection of its own, and leaves at once: "done", "given
     * up" by the database, or "failed", as outcome() reads it.
     *
     * @return int the process started
     */
    protected function elsewhere(callable $work): int
    {
        DB::disconnect();   // a connection must not be shared across a fork
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'Could not start a process.');
        if ($pid === 0) {
            $signal = SIGKILL;
            try {
                $work();
                $signal = SIGUSR1;
            } catch (Throwable $stopped) {
                $signal = $this->tells($stopped);
            } finally {
                // Leaves at once, without running the end of the test in the child.
                posix_kill(posix_getpid(), $signal);
            }
        }
        DB::reconnect();

        return $pid;
    }

    /**
     * Every table of the database but the list of its migrations, as another connection reads it: how many rows
     * it holds, and a digest of all of them. Only what was committed is seen from there.
     *
     * @return array<string, string>
     */
    protected function committed(): array
    {
        DB::reconnect();
        $stored = [];
        foreach (DB::select("select tablename from pg_tables where schemaname = current_schema() and tablename <> 'migrations' order by tablename") as $table) {
            $stored[$table->tablename] = DB::selectOne('select count(*) || \' row(s) \' || coalesce(md5(string_agg(t::text, \'|\' order by t::text)), \'\') as digest from "'.$table->tablename.'" t')->digest;
        }

        return $stored;
    }

    /** The file in which a second process says what stopped it: outcome() reads it into the message of a failure. */
    protected function reason(int $pid): string
    {
        return sys_get_temp_dir().'/simplebudget-concurrent-'.$pid.'.txt';
    }

    /**
     * In the second process: writes down what stopped it, and answers the signal it ends with — the
     * database giving it up (SIGUSR2), or anything else (SIGKILL).
     */
    protected function tells(Throwable $stopped): int
    {
        file_put_contents($this->reason(posix_getpid()), $stopped::class.': '.$stopped->getMessage());

        return $stopped instanceof PDOException ? SIGUSR2 : SIGKILL;
    }

    /** What the other connections to this database are doing, for a process that waited in vain. */
    protected function others(): string
    {
        DB::statement('select pg_stat_clear_snapshot()');
        $seen = DB::select('select pid, state, wait_event_type, wait_event, round(extract(epoch from clock_timestamp() - state_change)::numeric, 1) as seconds, left(query, 90) as query from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()');

        return 'Other connections: '.($seen === [] ? 'none' : implode(' | ', array_map(
            fn (object $one) => "{$one->pid} {$one->state} ".($one->wait_event_type ?? '-').'/'.($one->wait_event ?? '-')." for {$one->seconds} s [{$one->query}]", $seen,
        ))).'.';
    }

    /** Whether another connection holds this row, asked for up to ten seconds. */
    protected function isHeld(string $table, string $id): bool
    {
        $until = microtime(true) + 10;
        do {
            try {
                DB::select("select id from {$table} where id = ? for update nowait", [$id]);
            } catch (QueryException $busy) {
                if ($busy->getCode() === '55P03') {   // lock_not_available
                    return true;
                }
                throw $busy;
            }
            usleep(20000);
        } while (microtime(true) < $until);

        return false;
    }

    /** Whether another connection to this database is waiting for a lock, asked for up to ten seconds. */
    protected function anotherWaits(): bool
    {
        $until = microtime(true) + 10;
        do {
            // Inside a transaction PostgreSQL shows the connections as they were at the first look: a process that
            // reached the database after it — the other one, on a busy machine — would never be seen waiting.
            DB::statement('select pg_stat_clear_snapshot()');
            $waiting = DB::selectOne("select count(*) as n from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() and wait_event_type = 'Lock'")->n;
            if ($waiting > 0) {
                return true;
            }
            usleep(20000);
        } while (microtime(true) < $until);

        return false;
    }

    /**
     * How the second process ended: "done", "given up" by the database, or "failed" — and then how it
     * left (signal or exit code) and what it said had stopped it, so that a failure names its cause.
     */
    protected function outcome(int $pid): string
    {
        pcntl_waitpid($pid, $status);
        $why = '';
        if (is_file($this->reason($pid))) {
            $why = ' — '.file_get_contents($this->reason($pid));
            unlink($this->reason($pid));
        }
        $left = pcntl_wifsignaled($status) ? 'signal '.pcntl_wtermsig($status) : 'exit code '.pcntl_wexitstatus($status);

        return match (pcntl_wtermsig($status)) {
            SIGUSR1 => 'done',
            SIGUSR2 => 'given up'.$why,
            default => "failed ({$left})".$why,
        };
    }
}
