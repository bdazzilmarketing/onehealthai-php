<?php

namespace App\Database;

use App\Support\Js;
use PDO;

/**
 * One open transaction, already switched to its role by Db. Values are bound,
 * never interpolated.
 *
 * Statements keep a few PostgreSQL-style markers so call sites read as
 * before; they are rewritten here before the statement is prepared:
 *
 *   ?::jsonb        the value is JSON text, stored in jsonb's form (Jsonb)
 *   ?::uuid, ?::text, ?::int, ?::integer, ?::timestamptz
 *                   a plain parameter (the cast is implied by the column)
 *   in (?)          with a PHP list as the value: one parameter per item
 *                   (an empty list matches nothing)
 *
 * Bound booleans become 1/0 and ISO-8601 timestamps with an offset become
 * UTC DATETIME text. Rows come back as PostgreSQL returned them to PHP:
 * TINYINT(1) and comparison results as booleans, timestamps as
 * 'YYYY-MM-DD HH:MM:SS[.ffffff]+00', unscaled decimals without trailing zeros.
 */
final class Tx
{
    /** JSON columns: Tx::rows decodes them, as it decoded json/jsonb columns before. */
    public const JSON_COLUMNS = [
        'history', 'proposed', 'expanded_section_keys', 'details', 'dataset_versions', 'configuration_snapshot',
        'internal_calculation_snapshot', 'make_payload_snapshot', 'make_response_summary', 'email_recipients',
        'validation_summary', 'validation_issues', 'value',
    ];

    private const ISO_TIME = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(\.\d{1,9})?(Z|[+-]\d{2}(?::?\d{2})?)$/';

    public function __construct(private readonly PDO $pdo) {}

    /** @return list<array<string, mixed>> */
    public function select(string $sql, array $params = []): array
    {
        return $this->fetchAll($this->run($sql, $params));
    }

    /** @return array<string, mixed>|null */
    public function first(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($this->run($sql, $params))[0] ?? null;
    }

    /**
     * Rows shaped as the original application returned them to the browser:
     * numeric and float columns as numbers, timestamps as ISO text with a
     * colon in the offset, JSON columns decoded (objects stay objects).
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $statement = $this->run($sql, $params);
        $kinds = [];
        foreach ($this->columns($statement) as $name => $meta) {
            $kind = match (true) {
                in_array($meta['type'], ['NEWDECIMAL', 'DECIMAL', 'FLOAT', 'DOUBLE', 'LONGLONG'], true) && ! $meta['bool'] => 'number',
                in_array($meta['type'], ['DATETIME', 'TIMESTAMP'], true) => 'time',
                in_array($name, self::JSON_COLUMNS, true) && $meta['type'] !== 'TINY' => 'json',
                default => null,
            };
            if ($kind !== null) {
                $kinds[$name] = $kind;
            }
        }
        $rows = $this->fetchAll($statement);
        if ($kinds !== []) {
            foreach ($rows as &$row) {
                foreach ($kinds as $name => $kind) {
                    if ($row[$name] !== null) {
                        $row[$name] = match ($kind) {
                            'number' => is_int($row[$name]) ? $row[$name] : Js::toNumber((string) $row[$name]),
                            'time' => preg_replace('/([+-]\d\d)$/', '$1:00', preg_replace('/ /', 'T', $row[$name], 1)),
                            'json' => json_decode($row[$name], false, 512, JSON_THROW_ON_ERROR),
                        };
                    }
                }
            }
            unset($row);
        }

        return $rows;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $row = $this->first($sql, $params);

        return $row === null ? null : array_values($row)[0];
    }

    /** Rows affected. */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->run($sql, $params);
        $count = $statement->rowCount();
        $this->drain($statement);

        return $count;
    }

    /**
     * Calls a stored procedure; returns the rows of its first result set.
     *
     * @return list<array<string, mixed>>
     */
    public function call(string $procedure, array $params = []): array
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $procedure) !== 1) {
            throw new \InvalidArgumentException('Invalid procedure name');
        }
        $marks = implode(', ', array_fill(0, count($params), '?'));

        return $this->select("call {$procedure}({$marks})", $params);
    }

    private function run(string $sql, array $params): \PDOStatement
    {
        [$sql, $params] = self::rewrite($sql, array_values($params));
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_INT,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($index + 1, match (true) {
                is_bool($value) => (int) $value,
                is_float($value) => Js::number($value),
                is_string($value) && preg_match(self::ISO_TIME, $value) === 1 => self::utc($value),
                default => $value,
            }, $type);
        }
        $statement->execute();

        return $statement;
    }

    /**
     * Applies the parameter markers described on the class.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function rewrite(string $sql, array $params): array
    {
        $out = '';
        $values = [];
        $index = 0;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($char === "'" || $char === '"' || $char === '`') {
                $end = $i + 1;
                while ($end < $length && $sql[$end] !== $char) {
                    $end += $sql[$end] === '\\' ? 2 : 1;
                }
                $out .= substr($sql, $i, $end - $i + 1);
                $i = $end;

                continue;
            }
            if ($char !== '?') {
                $out .= $char;

                continue;
            }
            if (! array_key_exists($index, $params)) {
                throw new \InvalidArgumentException('Not enough parameters for the statement');
            }
            $value = $params[$index++];
            if (preg_match('/\G::(jsonb|uuid|text|integer|int|timestamptz)\b/', $sql, $m, 0, $i + 1) === 1) {
                $i += strlen($m[0]);
                if ($m[1] === 'jsonb' && is_string($value)) {
                    $value = Jsonb::normalize($value);
                }
            }
            if (is_array($value)) {
                if (! array_is_list($value)) {
                    throw new \InvalidArgumentException('List parameters must be lists');
                }
                if ($value === []) {
                    $out .= 'null';

                    continue;
                }
                $out .= implode(', ', array_fill(0, count($value), '?'));
                array_push($values, ...$value);

                continue;
            }
            $out .= '?';
            $values[] = $value;
        }
        if ($index !== count($params)) {
            throw new \InvalidArgumentException('Too many parameters for the statement');
        }

        return [$out, $values];
    }

    /** ISO-8601 with an offset to UTC 'Y-m-d H:i:s.u'. */
    private static function utc(string $value): string
    {
        $time = new \DateTimeImmutable(preg_replace('/(\.\d{6})\d+/', '$1', $value));

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** @return array<string, array{type: string, bool: bool, scale: int}> */
    private function columns(\PDOStatement $statement): array
    {
        $columns = [];
        for ($i = 0, $count = $statement->columnCount(); $i < $count; $i++) {
            $meta = $statement->getColumnMeta($i);
            $type = $meta['native_type'] ?? '';
            $columns[$meta['name']] = [
                'type' => $type,
                // TINYINT(1) columns and comparison/EXISTS results (one-digit integers).
                'bool' => in_array($type, ['TINY', 'LONG', 'LONGLONG'], true) && ($meta['len'] ?? 0) === 1,
                'scale' => (int) ($meta['precision'] ?? 0),
            ];
        }

        return $columns;
    }

    /** @return list<array<string, mixed>> */
    private function fetchAll(\PDOStatement $statement): array
    {
        if ($statement->columnCount() === 0) {
            $this->drain($statement);

            return [];
        }
        $columns = $this->columns($statement);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $this->drain($statement);
        foreach ($rows as &$row) {
            foreach ($columns as $name => $meta) {
                $value = $row[$name] ?? null;
                if ($value === null) {
                    continue;
                }
                if ($meta['bool']) {
                    $row[$name] = (bool) $value;
                } elseif ($meta['type'] === 'DATETIME' || $meta['type'] === 'TIMESTAMP') {
                    // PostgreSQL's timestamptz text: no trailing zeros in the fraction, +00.
                    $row[$name] = rtrim(rtrim((string) $value, '0'), '.').'+00';
                    if (! str_contains((string) $value, '.')) {
                        $row[$name] = $value.'+00';
                    }
                } elseif ($meta['type'] === 'NEWDECIMAL' && $meta['scale'] === 30 && str_contains((string) $value, '.')) {
                    $row[$name] = rtrim(rtrim((string) $value, '0'), '.');
                }
            }
        }
        unset($row);

        return $rows;
    }

    /** Reads past any further result sets (a CALL ends with one), so the connection is free for the next statement. */
    private function drain(\PDOStatement $statement): void
    {
        try {
            while ($statement->nextRowset()) {
            }
        } catch (\PDOException) {
        }
        $statement->closeCursor();
    }
}
