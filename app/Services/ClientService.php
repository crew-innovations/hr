<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Crypto;

/**
 * Client records with their identifying fields encrypted at rest (AES-256-GCM).
 * Because the fields are ciphertext in the database, sorting/searching happen in PHP after
 * decryption. This service is the single place that encrypts on save and decrypts on read.
 */
class ClientService
{
    /** Columns kept encrypted in the DB. */
    public const ENCRYPTED = ['name', 'company', 'email', 'phone', 'address', 'tax_number', 'notes'];

    /** Aliases these columns appear under in joined queries (e.g. c.name AS client_name). */
    private const ALIASES = ['client_name', 'client_company', 'client_address', 'client_email', 'client_tax'];

    public function enc(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return $v;
        }
        try {
            return Crypto::encrypt($v);
        } catch (\Throwable $e) {
            // never block saving a client because encryption is unavailable (e.g. APP_KEY missing)
            \App\Core\Logger::warning('Client field stored unencrypted (APP_KEY missing?)', ['error' => $e->getMessage()]);
            return $v;
        }
    }

    /** Safe decrypt: returns plaintext as-is (so any unencrypted/legacy value still shows). */
    public function dec(?string $v): ?string
    {
        if ($v === null || $v === '' || !str_starts_with($v, 'v1:')) {
            return $v;
        }
        try {
            return Crypto::decrypt($v);
        } catch (\Throwable) {
            return $v;
        }
    }

    /** Encrypts the client fields present in $data, ready to write. @param array<string,mixed> $data */
    public function encryptRow(array $data): array
    {
        foreach (self::ENCRYPTED as $f) {
            if (array_key_exists($f, $data)) {
                $data[$f] = $this->enc($data[$f] === null ? null : (string) $data[$f]);
            }
        }
        return $data;
    }

    /** Decrypts client fields (direct columns and joined aliases) on a row. @param array<string,mixed> $row */
    public function hydrate(array $row): array
    {
        foreach (self::ENCRYPTED as $f) {
            if (array_key_exists($f, $row)) {
                $row[$f] = $this->dec($row[$f]);
            }
        }
        foreach (self::ALIASES as $a) {
            if (array_key_exists($a, $row)) {
                $row[$a] = $this->dec($row[$a]);
            }
        }
        return $row;
    }

    /** @param list<array<string,mixed>> $rows */
    public function hydrateAll(array $rows): array
    {
        return array_map(fn ($r) => $this->hydrate($r), $rows);
    }

    /** Decrypted, name-sorted clients. @param ?list<int> $onlyIds restrict to these ids (for accounts staff) */
    public function all(?array $onlyIds = null): array
    {
        $sql = 'SELECT * FROM clients WHERE deleted_at IS NULL';
        $params = [];
        if ($onlyIds !== null) {
            if ($onlyIds === []) {
                return [];
            }
            [$in, $params] = \App\Core\Database::in(array_map('intval', $onlyIds), 'c');
            $sql .= ' AND id IN ' . $in;
        }
        $rows = $this->hydrateAll(\App\Core\App::db()->fetchAll($sql, $params));
        usort($rows, fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
        return $rows;
    }
}
