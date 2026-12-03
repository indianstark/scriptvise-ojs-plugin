<?php

/**
 * @file plugins/generic/scriptvise/classes/ScriptviseException.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ScriptviseException
 *
 * @brief An error from Scriptvise with a message that is safe to show to editors (no tokens, no secrets).
 *   `auth`: the journal must connect again. `retry`: temporary; the same request can be repeated.
 *   `code`: the partner API error code, e.g. words_exceed_quote. `extra`: the error body's other fields.
 */

namespace APP\plugins\generic\scriptvise\classes;

class ScriptviseException extends \RuntimeException
{
    public function __construct(string $message, int $status = 0, ?\Throwable $previous = null, public array $info = [])
    {
        parent::__construct($message, $status, $previous);
    }

    public function isAuth(): bool
    {
        return !empty($this->info['auth']);
    }

    public function isRetry(): bool
    {
        return !empty($this->info['retry']);
    }

    public function errorCode(): ?string
    {
        return $this->info['code'] ?? null;
    }

    public function extra(string $key): mixed
    {
        return $this->info['extra'][$key] ?? null;
    }
}
