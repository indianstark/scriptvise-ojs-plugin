<?php

/**
 * @file plugins/generic/scriptvise/classes/CheckService.php
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class CheckService
 *
 * @brief The check lifecycle for one submission file version: price (quote) → the editor confirms that exact price →
 *   the file is sent → status is read back (on view, by the open dialog, or when a signed webhook says "look again") →
 *   the report PDF is downloaded from Scriptvise on request. Nothing is sent before an editor confirms the price, and
 *   the price sent with the file is the confirmed one, so Scriptvise refuses rather than charges anything else.
 */

namespace APP\plugins\generic\scriptvise\classes;

use Illuminate\Support\Facades\DB;

class CheckService
{
    public const TABLE = 'scriptvise_checks';
    public const ACTIVE = ['queued', 'processing'];

    public function __construct(protected Connection $connection)
    {
    }

    /** The newest row for this file version and service, or null. */
    public function latest(int $submissionFileId, int $fileId, string $service): ?object
    {
        return DB::table(self::TABLE)
            ->where('context_id', $this->connection->contextId)
            ->where('submission_file_id', $submissionFileId)->where('file_id', $fileId)->where('service', $service)
            ->orderByDesc('scriptvise_check_row_id')->first();
    }

    /** Every row of this submission (all files and versions), newest first. */
    public function forSubmission(int $submissionId): array
    {
        return DB::table(self::TABLE)->where('context_id', $this->connection->contextId)->where('submission_id', $submissionId)
            ->orderByDesc('scriptvise_check_row_id')->get()->all();
    }

    public function find(int $rowId): ?object
    {
        return DB::table(self::TABLE)->where('context_id', $this->connection->contextId)->where('scriptvise_check_row_id', $rowId)->first();
    }

    public static function findByRemote(string $scriptviseCheckId, ?string $externalRef): ?object
    {
        $q = DB::table(self::TABLE)->where('scriptvise_check_id', $scriptviseCheckId);
        if ($externalRef) {
            $q->orWhere('external_ref', $externalRef);
        }
        return $q->first();
    }

    /**
     * Gets a price for this file version. Reuses a quote that is still valid for at least 2 minutes; otherwise asks
     * Scriptvise again (free: nothing is sent but the file's name, size, SHA-256 and estimated words).
     */
    public function quote(array $file, string $service, int $userId, ?int $words = null): object
    {
        $row = $this->latest($file['submissionFileId'], $file['fileId'], $service);
        if ($row && $row->status === 'quoted' && $row->file_sha256 === $file['sha256'] && $words === null
            && strtotime($row->quote_expires_at . ' UTC') > time() + 120) {
            return $row;
        }
        if ($row && in_array($row->status, ['queued', 'processing', 'completed'], true) && $row->file_sha256 === $file['sha256']) {
            return $row; // already checked (or running): never price the same version twice by accident
        }
        $words ??= WordCounter::estimate($file['contents'], $file['name']);
        $q = $this->connection->call(fn (ScriptviseClient $c, string $t) => $c->quote($t, $service, $file['name'], $file['sha256'], strlen($file['contents']), $words));
        $values = [
            'status' => 'quoted', 'quote_id' => (string) $q['quote_id'], 'amount' => (string) $q['amount'],
            'currency' => strtoupper((string) $q['currency']), 'word_limit' => isset($q['word_limit']) ? (int) $q['word_limit'] : null,
            'quote_words' => $words, 'quote_expires_at' => self::utc($q['expires_at'] ?? null) ?? gmdate('Y-m-d H:i:s', time() + 1800),
            'billing_account' => $q['billing_account']['name'] ?? null, 'error' => null, 'updated_at' => gmdate('Y-m-d H:i:s'),
            'environment' => $this->connection->environment(),
        ];
        if ($row && $row->status === 'quoted' && $row->file_sha256 === $file['sha256']) {
            DB::table(self::TABLE)->where('scriptvise_check_row_id', $row->scriptvise_check_row_id)->update($values);
            return $this->find($row->scriptvise_check_row_id);
        }
        $id = DB::table(self::TABLE)->insertGetId($values + [
            'context_id' => $this->connection->contextId, 'submission_id' => $file['submissionId'], 'submission_file_id' => $file['submissionFileId'],
            'file_id' => $file['fileId'], 'file_name' => mb_substr($file['name'], 0, 255), 'file_sha256' => $file['sha256'], 'service' => $service,
            'external_ref' => self::uuid(), 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s'),
        ], 'scriptvise_check_row_id');
        return $this->find($id);
    }

    /**
     * Sends the file with the price the editor confirmed. Returns the updated row. When Scriptvise counts more words
     * than the price covers, nothing is stored or charged there; the row gets the new price and must be confirmed again.
     */
    public function start(object $row, array $file, int $userId, string $confirmedAmount, bool $authorPermission): object
    {
        if ($row->status !== 'quoted') {
            return $row;
        }
        if ($row->file_sha256 !== $file['sha256'] || (int) $row->file_id !== $file['fileId']) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.fileChanged'));
        }
        if ($confirmedAmount !== $row->amount) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.priceChanged'));
        }
        if (in_array($row->service, ScriptviseClient::AUTHOR_PERMISSION_SERVICES, true) && !$authorPermission) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.authorPermission'));
        }
        if (strtotime($row->quote_expires_at . ' UTC') <= time() + 30) {
            $this->update($row, ['error' => __('plugins.generic.scriptvise.error.quoteExpired')]);
            return $this->quote($file, $row->service, $userId, $row->quote_words === null ? null : (int) $row->quote_words);
        }
        // One key per quote: a repeated click, a retry after a timeout or a second editor never creates a second check.
        $key = 'ojs-' . $row->external_ref . '-' . substr(hash('sha256', $row->quote_id), 0, 16);
        $this->update($row, ['idempotency_key' => $key, 'submitted_by' => $userId]);
        try {
            $c = $this->connection->call(fn (ScriptviseClient $client, string $t) => $client->submit($t, [
                'quoteId' => $row->quote_id, 'service' => $row->service, 'sha256' => $row->file_sha256, 'externalRef' => $row->external_ref,
                'confirmedAmount' => $row->amount, 'confirmedCurrency' => $row->currency, 'authorPermission' => $authorPermission,
                'contents' => $file['contents'], 'fileName' => $file['name'], 'mimeType' => $file['mimeType'], 'idempotencyKey' => $key,
            ]));
        } catch (ScriptviseException $e) {
            $code = $e->errorCode();
            if ($code === 'words_exceed_quote' && $e->extra('words')) {
                // Scriptvise's own count is higher than the price covers: price again for that count; the editor confirms.
                $requoted = $this->quote($file, $row->service, $userId, (int) $e->extra('words'));
                $this->update($requoted, ['error' => $e->getMessage()]);
                return $this->find($requoted->scriptvise_check_row_id);
            }
            if (in_array($code, ['quote_expired', 'quote_used', 'amount_mismatch'], true)) {
                $requoted = $this->quote($file, $row->service, $userId, $row->quote_words === null ? null : (int) $row->quote_words);
                $this->update($requoted, ['error' => $e->getMessage()]);
                return $this->find($requoted->scriptvise_check_row_id);
            }
            if (!$e->isRetry() && !$e->isAuth()) {
                $this->update($row, ['status' => 'failed', 'error' => $e->getMessage()]);
            }
            throw $e;
        }
        $this->apply($row, $c);
        return $this->find($row->scriptvise_check_row_id);
    }

    /** Reads the check's status back from Scriptvise (the only source of truth; webhooks only say "look again"). */
    public function refresh(object $row): object
    {
        if (!$row->scriptvise_check_id || !in_array($row->status, self::ACTIVE, true)) {
            return $row;
        }
        $c = $this->connection->call(fn (ScriptviseClient $client, string $t) => $client->check($t, $row->scriptvise_check_id));
        $this->apply($row, $c);
        return $this->find($row->scriptvise_check_row_id);
    }

    /** @return array{body: string, sha256: ?string} */
    public function report(object $row): array
    {
        if ($row->status !== 'completed' || !$row->scriptvise_check_id) {
            throw new ScriptviseException(__('plugins.generic.scriptvise.error.reportNotReady'));
        }
        // A passing fault (Scriptvise not reachable for a moment, 429, 5xx, report_not_ready, an incomplete download) is
        // retried twice, after 1 and 3 seconds, before the editor sees a message.
        foreach ([1, 3, null] as $wait) {
            try {
                return $this->connection->call(fn (ScriptviseClient $c, string $t) => $c->report($t, $row->scriptvise_check_id));
            } catch (ScriptviseException $e) {
                if ($e->errorCode() === 'report_deleted') {
                    $this->update($row, ['report_available' => 0]);
                }
                if ($wait === null || !($e->isRetry() || $e->errorCode() === 'report_not_ready')) {
                    throw $e;
                }
                sleep($wait);
            }
        }
        throw new ScriptviseException(__('plugins.generic.scriptvise.error.reportNotReady')); // (not reached)
    }

    /** Asks Scriptvise to delete the check (queued: cancelled, not charged; finished: report deleted). */
    public function withdraw(object $row): object
    {
        if ($row->scriptvise_check_id) {
            try {
                $this->connection->call(fn (ScriptviseClient $c, string $t) => $c->withdraw($t, $row->scriptvise_check_id));
            } catch (ScriptviseException $e) {
                if (($e->info['status'] ?? 0) !== 404) {
                    throw $e;
                }
            }
        }
        $this->update($row, ['status' => 'withdrawn', 'report_available' => 0, 'summary' => null]);
        return $this->find($row->scriptvise_check_row_id);
    }

    protected function apply(object $row, array $c): void
    {
        $status = (string) ($c['status'] ?? 'queued');
        $this->update($row, [
            'scriptvise_check_id' => (string) ($c['id'] ?? $row->scriptvise_check_id),
            'status' => in_array($status, ['queued', 'processing', 'completed', 'failed'], true) ? $status : 'processing',
            'words' => isset($c['words']) ? (int) $c['words'] : $row->words,
            'charge_status' => $c['charge']['status'] ?? $row->charge_status,
            'charge_amount' => $c['charge']['amount'] ?? $row->charge_amount,
            'report_available' => !empty($c['report_available']) ? 1 : 0,
            'summary' => isset($c['summary']) ? json_encode($c['summary']) : $row->summary,
            'error' => $status === 'failed' ? (string) ($c['error'] ?? __('plugins.generic.scriptvise.error.failed')) : null,
            'completed_at' => self::utc($c['completed_at'] ?? null) ?? $row->completed_at,
        ]);
    }

    protected function update(object $row, array $values): void
    {
        DB::table(self::TABLE)->where('scriptvise_check_row_id', $row->scriptvise_check_row_id)->update($values + ['updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    protected static function utc(?string $iso): ?string
    {
        if (!$iso || ($t = strtotime($iso)) === false) {
            return null;
        }
        return gmdate('Y-m-d H:i:s', $t);
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
