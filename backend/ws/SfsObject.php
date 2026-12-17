<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * SFS2X SFSObject — an ordered string-keyed map with typed values.
 *
 * Wire format (verified against the client bundle's `object2binary`):
 *
 *   SFS_OBJECT  : u8 type(18) | u16 count | count * ( u16 keyLen | key | value )
 *   SFS_ARRAY   : u8 type(17) | u16 count | count * value
 *   UTF_STRING  : u8 type(8)  | u16 byteLen | utf8 bytes
 *   TEXT        : u8 type(20) | u32 byteLen | utf8 bytes
 *   BYTE_ARRAY  : u8 type(10) | u32 count    | bytes
 *   INT_ARRAY   : u8 type(12) | u16 count    | count * u32
 *   UTF_STRING_ARRAY : u8 type(16) | u16 count | count * ( u16 len | bytes )
 */
final class SfsObject
{
    /** @var array<string, array{type:int, value:mixed}> */
    private array $data = [];

    /* ------------------------------------------------------------------
     * Typed setters
     * ---------------------------------------------------------------- */

    public function putNull(string $key): self
    {
        $this->data[$key] = ['type' => SfsType::NULL_T, 'value' => null];
        return $this;
    }

    public function putBool(string $key, bool $v): self
    {
        $this->data[$key] = ['type' => SfsType::BOOL, 'value' => $v];
        return $this;
    }

    public function putByte(string $key, int $v): self
    {
        $this->data[$key] = ['type' => SfsType::BYTE, 'value' => $v];
        return $this;
    }

    public function putShort(string $key, int $v): self
    {
        $this->data[$key] = ['type' => SfsType::SHORT, 'value' => $v];
        return $this;
    }

    public function putInt(string $key, int $v): self
    {
        $this->data[$key] = ['type' => SfsType::INT, 'value' => $v];
        return $this;
    }

    public function putLong(string $key, int $v): self
    {
        $this->data[$key] = ['type' => SfsType::LONG, 'value' => $v];
        return $this;
    }

    public function putFloat(string $key, float $v): self
    {
        $this->data[$key] = ['type' => SfsType::FLOAT, 'value' => $v];
        return $this;
    }

    public function putDouble(string $key, float $v): self
    {
        $this->data[$key] = ['type' => SfsType::DOUBLE, 'value' => $v];
        return $this;
    }

    public function putUtfString(string $key, string $v): self
    {
        $this->data[$key] = ['type' => SfsType::UTF_STRING, 'value' => $v];
        return $this;
    }

    public function putText(string $key, string $v): self
    {
        $this->data[$key] = ['type' => SfsType::TEXT, 'value' => $v];
        return $this;
    }

    /** @param list<bool> $v */
    public function putBoolArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::BOOL_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    public function putByteArray(string $key, string $v): self
    {
        $this->data[$key] = ['type' => SfsType::BYTE_ARRAY, 'value' => $v];
        return $this;
    }

    /** @param list<int> $v */
    public function putShortArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::SHORT_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    /** @param list<int> $v */
    public function putIntArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::INT_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    /** @param list<int> $v */
    public function putLongArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::LONG_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    /** @param list<float> $v */
    public function putFloatArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::FLOAT_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    /** @param list<float> $v */
    public function putDoubleArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::DOUBLE_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    /** @param list<string> $v */
    public function putUtfStringArray(string $key, array $v): self
    {
        $this->data[$key] = ['type' => SfsType::UTF_STRING_ARRAY, 'value' => array_values($v)];
        return $this;
    }

    public function putSfsObject(string $key, SfsObject $v): self
    {
        $this->data[$key] = ['type' => SfsType::SFS_OBJECT, 'value' => $v];
        return $this;
    }

    public function putSfsArray(string $key, SfsArray $v): self
    {
        $this->data[$key] = ['type' => SfsType::SFS_ARRAY, 'value' => $v];
        return $this;
    }

    /**
     * Convenience: store a PHP scalar/array with automatic type inference.
     * Used for the game payloads where the exact SFS type is not critical.
     */
    public function put(string $key, mixed $v): self
    {
        if ($v === null) {
            return $this->putNull($key);
        }
        if (is_bool($v)) {
            return $this->putBool($key, $v);
        }
        if (is_int($v)) {
            return $this->putLong($key, $v);
        }
        if (is_float($v)) {
            return $this->putDouble($key, $v);
        }
        if (is_string($v)) {
            return $this->putUtfString($key, $v);
        }
        if ($v instanceof SfsObject) {
            return $this->putSfsObject($key, $v);
        }
        if ($v instanceof SfsArray) {
            return $this->putSfsArray($key, $v);
        }
        if (is_array($v)) {
            return $this->putSfsArray($key, SfsArray::fromPhp($v));
        }
        return $this->putUtfString($key, (string)$v);
    }

    /* ------------------------------------------------------------------
     * Getters
     * ---------------------------------------------------------------- */

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function typeOf(string $key): ?int
    {
        return $this->data[$key]['type'] ?? null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key]['value'] : $default;
    }

    public function getString(string $key, string $default = ''): string
    {
        $v = $this->get($key, $default);
        return is_string($v) ? $v : (string)$v;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $v = $this->get($key, $default);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function getFloat(string $key, float $default = 0.0): float
    {
        $v = $this->get($key, $default);
        return is_numeric($v) ? (float)$v : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $v = $this->get($key, $default);
        return is_bool($v) ? $v : (bool)$v;
    }

    public function getSfsObject(string $key): ?SfsObject
    {
        $v = $this->get($key);
        return $v instanceof SfsObject ? $v : null;
    }

    public function getSfsArray(string $key): ?SfsArray
    {
        $v = $this->get($key);
        return $v instanceof SfsArray ? $v : null;
    }

    /** @return array<string, mixed> */
    public function keys(): array
    {
        return array_keys($this->data);
    }

    public function count(): int
    {
        return count($this->data);
    }

    /** Factory: empty SFSObject. */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Build from a PHP associative array. Nested associative arrays become
     * SFSObjects, list arrays become SFSArrays.
     */
    public static function fromPhp(array $arr): self
    {
        $o = new self();
        foreach ($arr as $k => $v) {
            if (is_array($v)) {
                if (array_is_list($v)) {
                    $o->putSfsArray((string)$k, SfsArray::fromPhp($v));
                } else {
                    $o->putSfsObject((string)$k, self::fromPhp($v));
                }
            } else {
                $o->put((string)$k, $v);
            }
        }
        return $o;
    }

    /** Recursively convert to plain PHP for logging / JSON. */
    public function toPhp(): array
    {
        $out = [];
        foreach ($this->data as $k => $entry) {
            $v = $entry['value'];
            if ($v instanceof SfsObject) {
                $out[$k] = $v->toPhp();
            } elseif ($v instanceof SfsArray) {
                $out[$k] = $v->toPhp();
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     * Binary encoding
     * ---------------------------------------------------------------- */

    public function toBinary(): string
    {
        $w = new ByteWriter();
        $w->u8(SfsType::SFS_OBJECT);
        $w->u16($this->count());

        foreach ($this->data as $key => $entry) {
            $keyBytes = $key;
            $w->u16(strlen($keyBytes));
            $w->raw($keyBytes);
            self::encodeValue($w, $entry['type'], $entry['value']);
        }

        return $w->bytes();
    }

    private static function encodeValue(ByteWriter $w, int $type, mixed $value): void
    {
        switch ($type) {
            case SfsType::NULL_T:
                $w->u8(SfsType::NULL_T);
                break;

            case SfsType::BOOL:
                $w->u8(SfsType::BOOL);
                $w->u8($value ? 1 : 0);
                break;

            case SfsType::BYTE:
                $w->u8(SfsType::BYTE);
                $w->u8((int)$value);
                break;

            case SfsType::SHORT:
                $w->u8(SfsType::SHORT);
                $w->u16((int)$value);
                break;

            case SfsType::INT:
                $w->u8(SfsType::INT);
                $w->u32((int)$value);
                break;

            case SfsType::LONG:
                $w->u8(SfsType::LONG);
                $w->i64((int)$value);
                break;

            case SfsType::FLOAT:
                $w->u8(SfsType::FLOAT);
                $w->f32((float)$value);
                break;

            case SfsType::DOUBLE:
                $w->u8(SfsType::DOUBLE);
                $w->f64((float)$value);
                break;

            case SfsType::UTF_STRING:
                $bytes = (string)$value;
                $w->u8(SfsType::UTF_STRING);
                $w->u16(strlen($bytes));
                $w->raw($bytes);
                break;

            case SfsType::TEXT:
                $bytes = (string)$value;
                $w->u8(SfsType::TEXT);
                $w->u32(strlen($bytes));
                $w->raw($bytes);
                break;

            case SfsType::BOOL_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::BOOL_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $b) {
                    $w->u8($b ? 1 : 0);
                }
                break;

            case SfsType::BYTE_ARRAY:
                $bytes = (string)$value;
                $w->u8(SfsType::BYTE_ARRAY);
                $w->u32(strlen($bytes));
                $w->raw($bytes);
                break;

            case SfsType::SHORT_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::SHORT_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $n) {
                    $w->u16((int)$n);
                }
                break;

            case SfsType::INT_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::INT_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $n) {
                    $w->u32((int)$n);
                }
                break;

            case SfsType::LONG_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::LONG_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $n) {
                    $w->i64((int)$n);
                }
                break;

            case SfsType::FLOAT_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::FLOAT_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $n) {
                    $w->f32((float)$n);
                }
                break;

            case SfsType::DOUBLE_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::DOUBLE_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $n) {
                    $w->f64((float)$n);
                }
                break;

            case SfsType::UTF_STRING_ARRAY:
                $arr = (array)$value;
                $w->u8(SfsType::UTF_STRING_ARRAY);
                $w->u16(count($arr));
                foreach ($arr as $s) {
                    $b = (string)$s;
                    $w->u16(strlen($b));
                    $w->raw($b);
                }
                break;

            case SfsType::SFS_ARRAY:
                /** @var SfsArray $value */
                $w->raw($value->toBinary());
                break;

            case SfsType::SFS_OBJECT:
                /** @var SfsObject $value */
                $w->raw($value->toBinary());
                break;

            default:
                throw new \RuntimeException('SfsObject: cannot encode type ' . SfsType::name($type));
        }
    }

    /* ------------------------------------------------------------------
     * Binary decoding
     * ---------------------------------------------------------------- */

    /**
     * Decode an SFSObject from the reader. The leading type byte MUST already
     * have been consumed by the caller when $typeAlreadyRead is true.
     */
    public static function fromReader(ByteReader $r, bool $typeAlreadyRead = false): self
    {
        if (!$typeAlreadyRead) {
            $type = $r->readUInt8();
            if ($type !== SfsType::SFS_OBJECT) {
                throw new \RuntimeException(
                    'SfsObject: expected SFS_OBJECT(18), got ' . SfsType::name($type)
                );
            }
        }

        $obj = new self();
        $count = $r->readUInt16();

        for ($i = 0; $i < $count; $i++) {
            $keyLen = $r->readUInt16();
            $key = $r->readBytes($keyLen);
            [$type, $value] = self::decodeValue($r);
            $obj->data[$key] = ['type' => $type, 'value' => $value];
        }

        return $obj;
    }

    /**
     * Decode one typed value (type byte included).
     *
     * @return array{0:int, 1:mixed} [type, value]
     */
    public static function decodeValue(ByteReader $r): array
    {
        $type = $r->readUInt8();

        switch ($type) {
            case SfsType::NULL_T:
                return [$type, null];

            case SfsType::BOOL:
                return [$type, $r->readUInt8() !== 0];

            case SfsType::BYTE:
                return [$type, $r->readInt8()];

            case SfsType::SHORT:
                return [$type, $r->readInt16()];

            case SfsType::INT:
                return [$type, $r->readInt32()];

            case SfsType::LONG:
                return [$type, $r->readInt64()];

            case SfsType::FLOAT:
                return [$type, $r->readFloat()];

            case SfsType::DOUBLE:
                return [$type, $r->readDouble()];

            case SfsType::UTF_STRING:
                return [$type, $r->readBytes($r->readUInt16())];

            case SfsType::TEXT:
                return [$type, $r->readBytes($r->readUInt32())];

            case SfsType::BOOL_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readUInt8() !== 0;
                }
                return [$type, $out];

            case SfsType::BYTE_ARRAY:
                return [$type, $r->readBytes($r->readUInt32())];

            case SfsType::SHORT_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readInt16();
                }
                return [$type, $out];

            case SfsType::INT_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readInt32();
                }
                return [$type, $out];

            case SfsType::LONG_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readInt64();
                }
                return [$type, $out];

            case SfsType::FLOAT_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readFloat();
                }
                return [$type, $out];

            case SfsType::DOUBLE_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readDouble();
                }
                return [$type, $out];

            case SfsType::UTF_STRING_ARRAY:
                $n = $r->readUInt16();
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $r->readBytes($r->readUInt16());
                }
                return [$type, $out];

            case SfsType::SFS_ARRAY:
                return [$type, SfsArray::fromReader($r, true)];

            case SfsType::SFS_OBJECT:
                return [$type, self::fromReader($r, true)];

            default:
                throw new \RuntimeException('SfsObject: cannot decode type ' . SfsType::name($type));
        }
    }
}

/**
 * SFS2X SFSArray — an ordered list of typed values.
 */
final class SfsArray
{
    /** @var list<array{type:int, value:mixed}> */
    private array $items = [];

    public static function create(): self
    {
        return new self();
    }

    public function addNull(): self
    {
        $this->items[] = ['type' => SfsType::NULL_T, 'value' => null];
        return $this;
    }

    public function addBool(bool $v): self
    {
        $this->items[] = ['type' => SfsType::BOOL, 'value' => $v];
        return $this;
    }

    public function addInt(int $v): self
    {
        $this->items[] = ['type' => SfsType::INT, 'value' => $v];
        return $this;
    }

    public function addLong(int $v): self
    {
        $this->items[] = ['type' => SfsType::LONG, 'value' => $v];
        return $this;
    }

    public function addDouble(float $v): self
    {
        $this->items[] = ['type' => SfsType::DOUBLE, 'value' => $v];
        return $this;
    }

    public function addUtfString(string $v): self
    {
        $this->items[] = ['type' => SfsType::UTF_STRING, 'value' => $v];
        return $this;
    }

    public function addSfsObject(SfsObject $v): self
    {
        $this->items[] = ['type' => SfsType::SFS_OBJECT, 'value' => $v];
        return $this;
    }

    public function addSfsArray(SfsArray $v): self
    {
        $this->items[] = ['type' => SfsType::SFS_ARRAY, 'value' => $v];
        return $this;
    }

    /** Auto-typed add. */
    public function add(mixed $v): self
    {
        if ($v === null) {
            return $this->addNull();
        }
        if (is_bool($v)) {
            return $this->addBool($v);
        }
        if (is_int($v)) {
            return $this->addLong($v);
        }
        if (is_float($v)) {
            return $this->addDouble($v);
        }
        if (is_string($v)) {
            return $this->addUtfString($v);
        }
        if ($v instanceof SfsObject) {
            return $this->addSfsObject($v);
        }
        if ($v instanceof SfsArray) {
            return $this->addSfsArray($v);
        }
        if (is_array($v)) {
            return $this->addSfsArray(self::fromPhp($v));
        }
        return $this->addUtfString((string)$v);
    }

    /**
     * Build from a PHP array. Associative arrays become SFSObjects,
     * list arrays become SFSArrays.
     */
    public static function fromPhp(array $arr): self
    {
        $a = new self();
        foreach ($arr as $v) {
            if (is_array($v)) {
                if (array_is_list($v)) {
                    $a->addSfsArray(self::fromPhp($v));
                } else {
                    $a->addSfsObject(SfsObject::fromPhp($v));
                }
            } else {
                $a->add($v);
            }
        }
        return $a;
    }

    public function size(): int
    {
        return count($this->items);
    }

    public function get(int $i): mixed
    {
        return $this->items[$i]['value'] ?? null;
    }

    public function getSfsObject(int $i): ?SfsObject
    {
        $v = $this->get($i);
        return $v instanceof SfsObject ? $v : null;
    }

    public function toPhp(): array
    {
        $out = [];
        foreach ($this->items as $entry) {
            $v = $entry['value'];
            if ($v instanceof SfsObject) {
                $out[] = $v->toPhp();
            } elseif ($v instanceof SfsArray) {
                $out[] = $v->toPhp();
            } else {
                $out[] = $v;
            }
        }
        return $out;
    }

    public function toBinary(): string
    {
        $w = new ByteWriter();
        $w->u8(SfsType::SFS_ARRAY);
        $w->u16($this->size());

        foreach ($this->items as $entry) {
            self::encodeItem($w, $entry['type'], $entry['value']);
        }

        return $w->bytes();
    }

    private static function encodeItem(ByteWriter $w, int $type, mixed $value): void
    {
        switch ($type) {
            case SfsType::SFS_ARRAY:
                /** @var SfsArray $value */
                $w->raw($value->toBinary());
                return;
            case SfsType::SFS_OBJECT:
                /** @var SfsObject $value */
                $w->raw($value->toBinary());
                return;
            default:
                self::encodeScalar($w, $type, $value);
        }
    }

    private static function encodeScalar(ByteWriter $w, int $type, mixed $value): void
    {
        switch ($type) {
            case SfsType::NULL_T:
                $w->u8(SfsType::NULL_T);
                break;
            case SfsType::BOOL:
                $w->u8(SfsType::BOOL)->u8($value ? 1 : 0);
                break;
            case SfsType::BYTE:
                $w->u8(SfsType::BYTE)->u8((int)$value);
                break;
            case SfsType::SHORT:
                $w->u8(SfsType::SHORT)->u16((int)$value);
                break;
            case SfsType::INT:
                $w->u8(SfsType::INT)->u32((int)$value);
                break;
            case SfsType::LONG:
                $w->u8(SfsType::LONG)->i64((int)$value);
                break;
            case SfsType::FLOAT:
                $w->u8(SfsType::FLOAT)->f32((float)$value);
                break;
            case SfsType::DOUBLE:
                $w->u8(SfsType::DOUBLE)->f64((float)$value);
                break;
            case SfsType::UTF_STRING:
                $b = (string)$value;
                $w->u8(SfsType::UTF_STRING)->u16(strlen($b))->raw($b);
                break;
            case SfsType::TEXT:
                $b = (string)$value;
                $w->u8(SfsType::TEXT)->u32(strlen($b))->raw($b);
                break;
            default:
                throw new \RuntimeException('SfsArray: cannot encode type ' . SfsType::name($type));
        }
    }

    public static function fromReader(ByteReader $r, bool $typeAlreadyRead = false): self
    {
        if (!$typeAlreadyRead) {
            $type = $r->readUInt8();
            if ($type !== SfsType::SFS_ARRAY) {
                throw new \RuntimeException(
                    'SfsArray: expected SFS_ARRAY(17), got ' . SfsType::name($type)
                );
            }
        }

        $arr = new self();
        $count = $r->readUInt16();

        for ($i = 0; $i < $count; $i++) {
            [$type, $value] = SfsObject::decodeValue($r);
            $arr->items[] = ['type' => $type, 'value' => $value];
        }

        return $arr;
    }
}
