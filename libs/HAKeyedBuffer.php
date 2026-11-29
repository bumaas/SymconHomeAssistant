<?php

declare(strict_types=1);

/**
 * Ein HAKeyedBlob, verteilt auf mehrere Instanz-Buffer, damit jeder unter der Warngrenze des Kernels bleibt.
 *
 * Grenzen der Instanz-Buffer, gemessen am 29.11.2026 an nuc und Testbox (9.1, Rust-Edition): Über 256 kB warnt der
 * Kernel bei jedem SetBuffer, über 512 kB kürzt er auf die letzten 512 kB (dem Blob fehlt dann der Kopf), und
 * über 1024 kB für alle Buffer einer Instanz zusammen löscht er alle. Die Doku zu SetBuffer nennt nur 256 kB und
 * 1024 kB je Buffer. Anlass: Ein Anwender mit Z-Wave JS UI (29.11.2026), dessen größtes Gerät seinen Kontext als
 * einen Blob von 434 kB ablegte.
 *
 * Aufbau: Teil 0 steht unter dem Namen selbst und trägt den Kopf des Aufrufers plus `_parts` (Zahl der Teile) und
 * `_gen` (Kennung dieses Schreibvorgangs). Teil i (ab 1) steht unter `<Name>#<i>` mit dem Kopf {"_gen": …}. Die
 * Zeilen bleiben in ihrer Reihenfolge, jeder Teil ist für sich ein gültiger HAKeyedBlob. Passt die Kennung eines
 * Teils nicht zu Teil 0 (ein zweiter Schreiber kam dazwischen), gilt der Inhalt als beschädigt.
 *
 * Ein Blob im alten Format (ein Buffer, Kopf ohne `_parts`) liest sich als ein Teil.
 */
final class HAKeyedBuffer
{
    /** Höchstens so viele Bytes je Teil, mit Abstand zur Warngrenze von 256 kB. */
    public const int PART_BYTES = 250000;
    /** Höchstens so viele Bytes für alle Teile zusammen; der Rest der 1024 kB bleibt den übrigen Buffern. */
    public const int MAX_BYTES = 512000;

    private const string KEY_GEN = '_gen';
    private const string KEY_PARTS = '_parts';
    private const string KEY_PART = '_part';
    private const string KEY_TOO_LARGE = '_tooLarge';

    /** @var array<int, string> geladene Teile */
    private array $parts;

    private function __construct(
        private readonly Closure $get,
        private readonly string $name,
        private readonly array $header,
        string $first,
        private readonly int $count,
        private readonly ?string $gen
    ) {
        $this->parts = [0 => $first];
    }

    public static function partName(string $name, int $index): string
    {
        return $index === 0 ? $name : $name . '#' . $index;
    }

    public static function isPartOf(string $bufferName, string $name): bool
    {
        return $bufferName === $name || (str_starts_with($bufferName, $name . '#') && ctype_digit(substr($bufferName, strlen($name) + 1)));
    }

    /**
     * Teilt Kopf und Zeilen auf. Liefert die Teile (Index 0 zuerst) und die Summe ihrer Bytes; `parts` ist null,
     * wenn eine einzelne Zeile nicht in einen Teil passt.
     *
     * @param iterable<array{0: string, 1: mixed}> $rows
     * @return array{parts: list<string>|null, bytes: int}
     * @throws JsonException
     */
    public static function pack(array $header, iterable $rows, int $extraFlags = 0): array
    {
        $gen = bin2hex(random_bytes(4));
        // Platz für den Kopf von Teil 0, mit großzügig angenommener Teilezahl.
        $firstHeaderBytes = strlen(HAKeyedBlob::encode($header + [self::KEY_PARTS => 9999, self::KEY_GEN => $gen], [])) + 1;
        $otherHeaderBytes = strlen(HAKeyedBlob::encode([self::KEY_GEN => $gen, self::KEY_PART => 9999], [])) + 1;

        $chunks = [[]];
        $used = $firstHeaderBytes;
        $tooLarge = false;
        foreach ($rows as [$key, $value]) {
            $line = HAKeyedBlob::encodeRow((string)$key, $value, $extraFlags);
            $lineBytes = strlen($line) + 1;
            if ($chunks[array_key_last($chunks)] !== [] && $used + $lineBytes > self::PART_BYTES) {
                $chunks[] = [];
                $used = $otherHeaderBytes;
            }
            if ($used + $lineBytes > self::PART_BYTES) {
                $tooLarge = true;
            }
            $chunks[array_key_last($chunks)][] = $line;
            $used += $lineBytes;
        }

        $parts = [];
        foreach ($chunks as $index => $lines) {
            $partHeader = $index === 0
                ? $header + [self::KEY_PARTS => count($chunks), self::KEY_GEN => $gen]
                : [self::KEY_GEN => $gen, self::KEY_PART => $index];
            $parts[] = implode("\n", array_merge([HAKeyedBlob::encode($partHeader, [])], $lines));
        }
        $bytes = array_sum(array_map('strlen', $parts));
        return ['parts' => $tooLarge ? null : $parts, 'bytes' => $bytes];
    }

    /**
     * Merker für einen Inhalt, der nicht in die Buffer passt: nur der Kopf des Aufrufers und die Bytes. Liegt er mit
     * demselben Kopf schon da, muss der Schreiber den Inhalt nicht erneut kodieren (ein Gerät über der Grenze baut
     * sonst je Meldung den ganzen Blob, um ihn gleich wieder zu verwerfen).
     *
     * @throws JsonException
     */
    public static function tooLargeMarker(array $header, int $bytes): string
    {
        return HAKeyedBlob::encode($header + [self::KEY_TOO_LARGE => $bytes], []);
    }

    /** Bytes aus dem Merker in Teil 0, wenn er zum Kopf passt; sonst null. */
    public static function tooLargeBytes(string $first, array $header): ?int
    {
        $stored = HAKeyedBlob::header($first);
        if ($stored === null || !is_int($stored[self::KEY_TOO_LARGE] ?? null)) {
            return null;
        }
        $bytes = $stored[self::KEY_TOO_LARGE];
        unset($stored[self::KEY_TOO_LARGE]);
        try {
            $same = HAKeyedBlob::encode($stored, []) === HAKeyedBlob::encode($header, []);
        } catch (JsonException) {
            return null;
        }
        return $same ? $bytes : null;
    }

    /** Öffnet den Inhalt zum Lesen; null, wenn Teil 0 leer ist, keinen lesbaren Kopf hat oder ein Merker ist. */
    public static function open(Closure $get, string $name): ?self
    {
        $first = $get($name);
        $header = HAKeyedBlob::header($first);
        if ($header === null) {
            return null;
        }
        if (array_key_exists(self::KEY_TOO_LARGE, $header)) {
            return null;
        }
        $count = $header[self::KEY_PARTS] ?? 1;
        $gen = $header[self::KEY_GEN] ?? null;
        if (!is_int($count) || $count < 1 || ($gen !== null && !is_string($gen))) {
            return null;
        }
        unset($header[self::KEY_PARTS], $header[self::KEY_GEN]);
        return new self($get, $name, $header, $first, $count, $gen);
    }

    /** Der Kopf des Aufrufers (ohne die Angaben der Aufteilung). */
    public function header(): array
    {
        return $this->header;
    }

    /**
     * Eine Zeile über ihren Schlüssel; kommt er mehrfach vor, gewinnt das letzte Vorkommen (wie HAKeyedBlob::row).
     *
     * @return array|false|null null, wenn es den Schlüssel nicht gibt; false, wenn die Zeile oder ein Teil
     *                          beschädigt ist
     * @throws JsonException wenn der Schlüssel kein gültiges UTF-8 ist
     */
    public function row(string $key): array|false|null
    {
        for ($index = $this->count - 1; $index >= 0; $index--) {
            $part = $this->part($index);
            if ($part === null) {
                return false;
            }
            $row = HAKeyedBlob::row($part, $key);
            if ($row !== null) {
                return $row;
            }
        }
        return null;
    }

    /** @return list<mixed>|null alle Werte in ihrer Reihenfolge; null, wenn ein Teil oder eine Zeile beschädigt ist */
    public function rows(): ?array
    {
        $values = [];
        for ($index = 0; $index < $this->count; $index++) {
            $part = $this->part($index);
            $rows = $part === null ? null : HAKeyedBlob::rows($part);
            if ($rows === null) {
                return null;
            }
            array_push($values, ...$rows);
        }
        return $values;
    }

    /** Bytes der bisher gelesenen Teile. */
    public function bytes(): int
    {
        return array_sum(array_map('strlen', $this->parts));
    }

    private function part(int $index): ?string
    {
        if (isset($this->parts[$index])) {
            return $this->parts[$index];
        }
        $part = ($this->get)(self::partName($this->name, $index));
        $header = HAKeyedBlob::header($part);
        if ($header === null || ($header[self::KEY_GEN] ?? null) !== $this->gen || ($header[self::KEY_PART] ?? null) !== $index) {
            return null;
        }
        return $this->parts[$index] = $part;
    }
}

/**
 * Lesen und Schreiben eines HAKeyedBuffer aus einem Modul (GetBuffer, SetBuffer und GetBufferList sind dort
 * geschützt). Gemeinsamer Weg für den Konfigurations-Cache des klassischen Geräts und den Verarbeitungskontext des
 * MQTT Discovery Device.
 */
trait HAKeyedBufferTrait
{
    private function openKeyedBuffer(string $name): ?HAKeyedBuffer
    {
        return HAKeyedBuffer::open(fn(string $part): string => $this->GetBuffer($part), $name);
    }

    /**
     * Legt Kopf und Zeilen ab. Über HAKeyedBuffer::MAX_BYTES, oder wenn eine Zeile allein nicht in einen Teil passt,
     * bleibt nur ein Merker mit dem Kopf liegen; ein weiterer Aufruf mit demselben Kopf kodiert dann nichts.
     *
     * @param iterable<array{0: string, 1: mixed}> $rows
     * @return array{stored: bool, bytes: int}
     * @throws JsonException
     */
    private function writeKeyedBuffer(string $name, array $header, iterable $rows, int $extraFlags = 0): array
    {
        $known = HAKeyedBuffer::tooLargeBytes($this->GetBuffer($name), $header);
        if ($known !== null) {
            return ['stored' => false, 'bytes' => $known];
        }

        $packed = HAKeyedBuffer::pack($header, $rows, $extraFlags);
        $parts = $packed['parts'];
        if ($parts === null || $packed['bytes'] > HAKeyedBuffer::MAX_BYTES) {
            $this->clearKeyedBuffer($name);
            $this->SetBuffer($name, HAKeyedBuffer::tooLargeMarker($header, $packed['bytes']));
            return ['stored' => false, 'bytes' => $packed['bytes']];
        }

        // Teile eines früheren, größeren Stands zuerst weg, damit sie nicht in die Summe der Instanz zählen.
        foreach ($this->GetBufferList() as $bufferName) {
            if (HAKeyedBuffer::isPartOf($bufferName, $name) && (int)substr($bufferName, strlen($name) + 1) >= count($parts)) {
                $this->SetBuffer($bufferName, '');
            }
        }
        // Teil 0 zuletzt: Erst mit ihm gilt die neue Kennung, ein Leser vorher sieht den alten Stand oder Beschädigung.
        for ($index = count($parts) - 1; $index >= 0; $index--) {
            $this->SetBuffer(HAKeyedBuffer::partName($name, $index), $parts[$index]);
        }
        return ['stored' => true, 'bytes' => $packed['bytes']];
    }

    private function clearKeyedBuffer(string $name): void
    {
        foreach ($this->GetBufferList() as $bufferName) {
            if (HAKeyedBuffer::isPartOf($bufferName, $name)) {
                $this->SetBuffer($bufferName, '');
            }
        }
    }
}
