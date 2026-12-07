<?php

namespace App\Database;

use InvalidArgumentException;

/**
 * Writes JSON text the way PostgreSQL's jsonb stores and prints it: object
 * keys sorted (shorter keys first, then byte order; the last duplicate wins),
 * ", " and ": " separators, numbers as written, strings with only the
 * escapes jsonb prints. MySQL normalises its JSON column the same way;
 * MariaDB keeps the text it is given, so values are normalised before they
 * are stored and both servers return the text PostgreSQL returned.
 */
final class Jsonb
{
    private int $at = 0;

    private function __construct(private readonly string $text) {}

    public static function normalize(string $json): string
    {
        $parser = new self($json);
        $value = $parser->value();
        $parser->space();
        if ($parser->at !== strlen($json)) {
            throw new InvalidArgumentException('invalid input syntax for type json');
        }

        return $value;
    }

    private function value(): string
    {
        $this->space();
        $char = $this->text[$this->at] ?? '';

        return match (true) {
            $char === '{' => $this->object(),
            $char === '[' => $this->array(),
            $char === '"' => self::quote($this->string()),
            default => $this->scalar(),
        };
    }

    private function object(): string
    {
        $this->at++;
        $members = [];
        $this->space();
        if (($this->text[$this->at] ?? '') === '}') {
            $this->at++;

            return '{}';
        }
        while (true) {
            $this->space();
            if (($this->text[$this->at] ?? '') !== '"') {
                throw new InvalidArgumentException('invalid input syntax for type json');
            }
            $key = $this->string();
            $this->space();
            $this->expect(':');
            $members[$key] = $this->value();
            $this->space();
            $char = $this->text[$this->at++] ?? '';
            if ($char === '}') {
                break;
            }
            if ($char !== ',') {
                throw new InvalidArgumentException('invalid input syntax for type json');
            }
        }
        uksort($members, fn ($a, $b) => strlen((string) $a) <=> strlen((string) $b) ?: strcmp((string) $a, (string) $b));
        $parts = [];
        foreach ($members as $key => $value) {
            $parts[] = self::quote((string) $key).': '.$value;
        }

        return '{'.implode(', ', $parts).'}';
    }

    private function array(): string
    {
        $this->at++;
        $items = [];
        $this->space();
        if (($this->text[$this->at] ?? '') === ']') {
            $this->at++;

            return '[]';
        }
        while (true) {
            $items[] = $this->value();
            $this->space();
            $char = $this->text[$this->at++] ?? '';
            if ($char === ']') {
                break;
            }
            if ($char !== ',') {
                throw new InvalidArgumentException('invalid input syntax for type json');
            }
        }

        return '['.implode(', ', $items).']';
    }

    private function string(): string
    {
        if (preg_match('/\G"(?:[^"\\\\\x00-\x1f]|\\\\["\\\\\/bfnrt]|\\\\u[0-9a-fA-F]{4})*"/', $this->text, $m, 0, $this->at) !== 1) {
            throw new InvalidArgumentException('invalid input syntax for type json');
        }
        $this->at += strlen($m[0]);

        return json_decode($m[0], false, 2, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function scalar(): string
    {
        if (preg_match('/\G(?:true|false|null|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)/', $this->text, $m, 0, $this->at) !== 1) {
            throw new InvalidArgumentException('invalid input syntax for type json');
        }
        $this->at += strlen($m[0]);

        return $m[0];
    }

    private function expect(string $char): void
    {
        if (($this->text[$this->at] ?? '') !== $char) {
            throw new InvalidArgumentException('invalid input syntax for type json');
        }
        $this->at++;
    }

    private function space(): void
    {
        $this->at += strspn($this->text, " \t\r\n", $this->at);
    }

    /** jsonb's string output: escapes only quote, backslash and control characters. */
    private static function quote(string $value): string
    {
        return '"'.preg_replace_callback('/["\\\\\x00-\x1f]/', fn ($m) => match ($m[0]) {
            '"' => '\\"', '\\' => '\\\\', "\x08" => '\\b', "\f" => '\\f', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t',
            default => sprintf('\\u%04x', ord($m[0])),
        }, $value).'"';
    }
}
