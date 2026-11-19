<?php

declare(strict_types=1);

/**
 * Domain exceptions shared by the API layer.
 *
 * They live in their own file so the pure modules (validation, analytics, import) and
 * their tests can be loaded without starting a session or opening a database connection.
 */

/**
 * The row changed under the writer. `current()` carries the version the database holds now,
 * which the conflict dialog shows beside the version the caller was about to save.
 */
class ConflictException extends DomainException
{
    public function __construct(string $message, private array $current = [])
    {
        parent::__construct($message);
    }

    public function current(): array
    {
        return $this->current;
    }
}

/** A write was refused by field validation. `status()` is the HTTP code the router answers with. */
class ValidationException extends DomainException
{
    public function __construct(string $message, private int $status = 422)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
