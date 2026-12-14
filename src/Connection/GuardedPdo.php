<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Connection;

use MethorZ\SwiftDb\Exception\ConnectionException;
use MethorZ\SwiftDb\Exception\TransactionLostException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * The PDO a Connection hands out: every way into the session is guarded
 *
 * After a transaction loss it refuses statements, transaction starts and commits (TransactionLostException) until
 * the loss is acknowledged by rollBack(), a ROLLBACK statement or the Connection. Failures are recorded as they
 * happen, also for statements run directly on this PDO and for statements it prepared (GuardedStatement, unless
 * the configuration sets its own PDO::ATTR_STATEMENT_CLASS or uses PDO::ATTR_PERSISTENT). Behaves like PDO otherwise.
 *
 * A MySQL session never runs with a client character set in which identifier quoting is unsafe (ClientCharset):
 * such a session is refused when it opens, and a statement that may switch to one (ClientCharset::mayChange()) is
 * checked after it ran; a switch to an unsafe one is undone and refused.
 *
 * @internal
 */
final class GuardedPdo extends PDO
{
    private readonly SessionGuard $guard;

    private ?bool $rollbackOnTimeout = null;

    /**
     * Last client character set settings of this MySQL session that were seen to be safe (client, results,
     * collation_connection); null for other drivers
     *
     * @var array{string, string|null, string}|null
     */
    private ?array $safeCharset = null;

    /**
     * A statement that may have switched the client character set has not been verified yet
     */
    private bool $charsetPending = false;

    /**
     * An unsafe client character set could not be undone: this session is not used any more, also not through
     * references to this PDO or its statements kept elsewhere
     */
    private bool $retired = false;

    /**
     * @param array<int, mixed> $options
     * @throws ConnectionException When the session's client character set makes identifier quoting unsafe, from
     *                             whatever source (DSN, init command, server default, server configuration)
     */
    public function __construct(
        SessionState $state,
        string $dsn,
        ?string $username,
        ?string $password,
        array $options,
    ) {
        parent::__construct($dsn, $username, $password, $options);

        if ($this->isMysql()) {
            $charset = $this->readCharset();

            if (ClientCharset::isUnsafe($charset[0])) {
                throw ConnectionException::unsafeClientCharset($charset[0]);
            }

            $this->safeCharset = $charset;
        }

        $this->guard = new SessionGuard($state, $state->advanceGeneration());
        $this->guard->attach($this, $this->autocommitOffAtConnect());

        // PDO refuses a statement class on persistent connections
        $persistent = (bool) ($options[PDO::ATTR_PERSISTENT] ?? false);

        if (!array_key_exists(PDO::ATTR_STATEMENT_CLASS, $options) && !$persistent) {
            parent::setAttribute(PDO::ATTR_STATEMENT_CLASS, [GuardedStatement::class, [$this->guard]]);
        }
    }

    /**
     * @internal
     */
    public function guard(): SessionGuard
    {
        return $this->guard;
    }

    public function exec(string $statement): int|false
    {
        if ($this->acknowledgesLoss($statement)) {
            return 0;
        }

        /** @var int|false */
        return $this->guarded($statement, true, fn (): int|false => parent::exec($statement));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->acknowledgesLoss($query);

        /** @var PDOStatement|false */
        return $this->guarded(
            $query,
            true,
            fn (): PDOStatement|false => $fetchMode === null
                ? parent::query($query)
                : parent::query($query, $fetchMode, ...$fetchModeArgs),
        );
    }

    /**
     * @param array<int, mixed> $options
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->guard->state()->loss() !== null && SqlInspector::isRollback($query)) {
            // Runs as an acknowledgement when executed (GuardedStatement)
            return parent::prepare($query, $options);
        }

        /** @var PDOStatement|false $statement */
        $statement = $this->guarded($query, false, fn (): PDOStatement|false => parent::prepare($query, $options));

        if ($statement !== false && !$statement instanceof GuardedStatement) {
            // Its execution is not seen (own statement class or persistent connection): verify before the next one
            $this->statementSent($query, false);
        }

        return $statement;
    }

    public function beginTransaction(): bool
    {
        /** @var bool */
        return $this->guarded('START TRANSACTION', true, fn (): bool => parent::beginTransaction());
    }

    /**
     * Never reports success for a lost transaction; a session that ends during COMMIT has an unknown outcome
     */
    public function commit(): bool
    {
        $this->assertNotRetired();
        $this->guard->assertUsable();

        try {
            $committed = parent::commit();
        } catch (PDOException $e) {
            throw $this->guard->lossFor($e, true, 'COMMIT', true, true) ?? $e;
        }

        $this->guard->succeeded('COMMIT');

        return $committed;
    }

    /**
     * Rolls back, or acknowledges a transaction loss
     *
     * After a loss of this session the server has already discarded the transaction: the loss is cleared and true
     * returned (a live session after a deadlock also receives the ROLLBACK). A session that ends during the ROLLBACK
     * has discarded the transaction as well, so that also returns true.
     */
    public function rollBack(): bool
    {
        $state = $this->guard->state();

        if ($state->loss() !== null && $state->lossGeneration() === $this->guard->generation()) {
            $keepSession = $state->lossKeepsSession() && $this->guard->isCurrent();
            $state->clearLoss();

            if ($keepSession && parent::inTransaction()) {
                $this->rollBackEndingSession();
            }

            return true;
        }

        $state->assertUsable();

        return $this->rollBackEndingSession() ?? true;
    }

    public function setAttribute(int $attribute, mixed $value): bool
    {
        $set = parent::setAttribute($attribute, $value);

        if ($set && $attribute === PDO::ATTR_AUTOCOMMIT && $this->isMysql()) {
            $this->guard->setAutocommitOff(!(bool) $value);
        }

        return $set;
    }

    /**
     * innodb_rollback_on_timeout of this session (read once); true when it cannot be read
     *
     * @internal
     */
    public function rollsBackOnLockWaitTimeout(): bool
    {
        if ($this->rollbackOnTimeout !== null) {
            return $this->rollbackOnTimeout;
        }

        try {
            $stmt = parent::query('SELECT @@innodb_rollback_on_timeout');
            $value = $stmt === false ? false : $stmt->fetchColumn();
        } catch (PDOException) {
            return true;
        }

        if (!is_numeric($value)) {
            return true;
        }

        return $this->rollbackOnTimeout = (int) $value === 1;
    }

    /**
     * parent::rollBack(), treating a session that ends meanwhile as rolled back
     */
    private function rollBackEndingSession(): ?bool
    {
        try {
            $rolledBack = parent::rollBack();
        } catch (PDOException $e) {
            if (!ConnectionErrors::isSessionEnded($e)) {
                throw $e;
            }

            if ($this->guard->isCurrent()) {
                $this->guard->state()->sessionEnded();
            }

            return null;
        }

        $this->guard->succeeded('ROLLBACK');

        return $rolledBack;
    }

    /**
     * A ROLLBACK statement after a transaction loss acknowledges the loss
     */
    private function acknowledgesLoss(string $sql): bool
    {
        if ($this->guard->state()->loss() === null || !SqlInspector::isRollback($sql)) {
            return false;
        }

        $this->rollBack();

        return true;
    }

    /**
     * @param callable(): mixed $operation
     */
    private function guarded(string $sql, bool $statementSent, callable $operation): mixed
    {
        $this->guard->assertUsable();
        $this->verifyClientCharset();
        $mayHaveTransaction = $this->guard->mayHaveTransaction();

        try {
            $result = $operation();
        } catch (PDOException $e) {
            if ($statementSent) {
                // Checked before the next statement, so this error reaches the caller unchanged
                $this->statementSent($sql, false);
            }

            throw $this->guard->lossFor($e, $mayHaveTransaction, $sql, $statementSent) ?? $e;
        }

        if ($statementSent) {
            if ($result !== false) {
                $this->guard->succeeded($sql);
            }

            $this->statementSent($sql, $result !== false && (!$result instanceof PDOStatement
                || ($result->columnCount() === 0 && !ClientCharset::hasMultipleStatements($sql))));
        }

        return $result;
    }

    /**
     * Records a statement sent on this session (also one that failed)
     *
     * A statement that may have switched the client character set is verified right away when it left no result
     * set open, otherwise before the next statement. A query() or statement with several statements may have
     * further results the caller has not read yet, so it is verified before the next statement. So is an ordinary
     * statement whose text is one statement or several depending on how the session reads it
     * (ClientCharset::checkCanWait()), so that its lastInsertId() stays intact.
     *
     * @internal
     *
     * @throws ConnectionException When it switched to an unsafe client character set (see verifyClientCharset())
     */
    public function statementSent(string $sql, bool $noOpenResult): void
    {
        if ($this->safeCharset === null || !ClientCharset::mayChange($sql)) {
            return;
        }

        $this->charsetPending = true;

        if ($noOpenResult && !ClientCharset::checkCanWait($sql)) {
            $this->verifyClientCharset(true);
        }
    }

    /**
     * Settles a pending switch of the client character set: an unsafe one is undone and refused
     *
     * The last safe settings (client and results character set, connection collation) are restored, so the session
     * and an open transaction go on. When they cannot be restored, the session is retired: the Connection opens a
     * new one for its next statement, an open transaction counts as lost, and this PDO and its statements refuse
     * every further statement.
     *
     * Right after a statement ($afterStatement) a check that cannot read the character set does not throw, because
     * the statement itself ran: the check stays pending and runs before the next statement, which it fails.
     *
     * @internal
     *
     * @throws ConnectionException When the session was switched to an unsafe client character set, its character
     *                             set could not be verified, or the session was retired
     * @throws PDOException When the character set cannot be read before a statement
     */
    public function verifyClientCharset(bool $afterStatement = false): void
    {
        $this->assertNotRetired();

        if (!$this->charsetPending || $this->safeCharset === null) {
            return;
        }

        if (!$this->guard->isCurrent()) {
            // The session is gone; the next one is verified when it opens
            $this->charsetPending = false;

            return;
        }

        $mayHaveTransaction = $this->guard->mayHaveTransaction();

        try {
            $charset = $this->readCharset();
        } catch (PDOException $e) {
            // Records a lost session or transaction either way
            $failure = $this->guard->lossFor($e, $mayHaveTransaction, null, false) ?? $e;

            if ($afterStatement) {
                return;
            }

            throw $failure;
        } catch (ConnectionException $e) {
            if ($afterStatement) {
                return;
            }

            throw $e;
        }

        $this->charsetPending = false;

        if (!ClientCharset::isUnsafe($charset[0])) {
            $this->safeCharset = $charset;

            return;
        }

        [$client, $results, $collation] = $this->safeCharset;
        $failure = null;

        try {
            $restored = parent::exec(sprintf(
                "SET character_set_client = '%s', character_set_results = %s, collation_connection = '%s'",
                $client,
                $results === null ? 'NULL' : "'" . $results . "'",
                $collation,
            ));
        } catch (PDOException $e) {
            $this->guard->lossFor($e, $mayHaveTransaction, null, false);
            $restored = false;
            $failure = $e;
        }

        if ($restored === false) {
            $this->retireSession();

            throw ConnectionException::clientCharsetUnverified($failure);
        }

        throw ConnectionException::clientCharsetSwitchRefused($charset[0]);
    }

    /**
     * Client character set, results character set and connection collation of this session
     *
     * @return array{string, string|null, string}
     *
     * @throws ConnectionException When they cannot be read (also with a silent error mode)
     * @throws PDOException When the query fails with the exception error mode
     */
    private function readCharset(): array
    {
        $stmt = parent::query('SELECT @@character_set_client, @@character_set_results, @@collation_connection');
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_NUM);

        if (!is_array($row) || count($row) !== 3) {
            throw ConnectionException::clientCharsetUnverified();
        }

        [$client, $results, $collation] = $row;

        if ($results === '') {
            // PDO::ATTR_ORACLE_NULLS = PDO::NULL_TO_STRING reads NULL (no conversion of results) as ''; no
            // character set has an empty name
            $results = null;
        }

        // Restored verbatim into a SET statement: only plain names are accepted
        foreach ([$client, $results ?? 'NULL', $collation] as $name) {
            if (!is_string($name) || preg_match('/^\w+$/D', $name) !== 1) {
                throw ConnectionException::clientCharsetUnverified();
            }
        }

        /** @var string $client */
        /** @var string|null $results */
        /** @var string $collation */
        return [$client, $results, $collation];
    }

    /**
     * Ends the use of this session: the Connection opens a new one, an open transaction on it counts as lost
     */
    private function retireSession(): void
    {
        $this->retired = true;

        if (!$this->guard->isCurrent()) {
            return;
        }

        $state = $this->guard->state();

        if ($state->loss() === null && $this->guard->inTransaction()) {
            $state->recordLoss(TransactionLostException::closedInTransaction(), false, $this->guard->generation());
        }

        $state->sessionEnded();
    }

    /**
     * @throws ConnectionException When the session was retired (retireSession())
     */
    private function assertNotRetired(): void
    {
        if ($this->retired) {
            throw ConnectionException::clientCharsetUnverified();
        }
    }

    private function autocommitOffAtConnect(): bool
    {
        return $this->isMysql() && !(bool) parent::getAttribute(PDO::ATTR_AUTOCOMMIT);
    }

    private function isMysql(): bool
    {
        return parent::getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }
}
