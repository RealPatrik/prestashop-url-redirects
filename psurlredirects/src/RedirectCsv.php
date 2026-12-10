<?php

namespace PsUrlRedirects;

use DomainException;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class RedirectCsv
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const COLUMNS = ['source', 'target', 'status', 'active', 'forward_query', 'target_type', 'target_id'];

    public static function read(string $path): \Generator
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new DomainException('CSV súbor sa nedá načítať.');
        }

        try {
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }
            $start = ftell($stream);
            $columns = [];
            $delimiter = ';';
            foreach ([';', ',', "\t"] as $candidate) {
                fseek($stream, $start);
                $row = fgetcsv($stream, 0, $candidate, '"', '');
                $header = $row ? array_map(static fn ($value) => strtolower(trim((string) $value)), $row) : [];
                if (in_array('source', $header, true) && in_array('target', $header, true)) {
                    $columns = $header;
                    $delimiter = $candidate;
                    break;
                }
            }
            if (!$columns || array_diff($columns, self::COLUMNS) || count($columns) !== count(array_unique($columns))) {
                throw new DomainException('CSV vyžaduje hlavičku so stĺpcami source a target. Ostatné stĺpce zo vzoru sú voliteľné.');
            }

            $record = 1;
            while (($fields = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                ++$record;
                if ($record > RuleStore::MAX_RULES + 1) {
                    throw new DomainException('CSV môže obsahovať najviac 10 000 záznamov.');
                }
                if (count($fields) === 1 && trim((string) $fields[0]) === '') {
                    continue;
                }

                yield $record => count($fields) === count($columns)
                    ? array_combine($columns, $fields) : null;
            }
        } finally {
            fclose($stream);
        }
    }

    public static function write($stream, array $rules): void
    {
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, self::COLUMNS, ';', '"', '');
        foreach ($rules as $source => $rule) {
            // Validated URLs always start with / or http(s), so spreadsheet cells are plain text.
            fputcsv($stream, [
                $source, $rule['target'], $rule['status'], (int) $rule['active'], (int) ($rule['forward_query'] ?? false),
                $rule['target_type'] ?? '', $rule['target_id'] ?? '',
            ], ';', '"', '');
        }
    }
}
