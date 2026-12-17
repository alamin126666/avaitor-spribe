<?php
declare(strict_types=1);

namespace Avaaitor\Ws;

/**
 * Big-endian binary reader for the SFS2X wire format.
 *
 * SFS2X (SmartFoxServer 2X) serialises every primitive in network byte order
 * (big-endian), so all multi-byte reads go through pack()/unpack() with the
 * big-endian format codes:
 *
 *   n = uint16 BE      N = uint32 BE      J = uint64 BE
 *   G = float32 BE     E = float64 BE
 */
final class ByteReader
{
    private string $buf;
    private int $pos = 0;
    private int $len;

    public function __construct(string $buf = '')
    {
        $this->buf = $buf;
        $this->len = strlen($buf);
    }

    public function remaining(): int
    {
        return $this->len - $this->pos;
    }

    public function position(): int
    {
        return $this->pos;
    }

    public function eof(): bool
    {
        return $this->pos >= $this->len;
    }

    private function need(int $n): void
    {
        if ($this->pos + $n > $this->len) {
            throw new \RuntimeException(sprintf(
                'ByteReader underflow: need %d byte(s) at offset %d, only %d available',
                $n,
                $this->pos,
                $this->len - $this->pos
            ));
        }
    }

    public function readUInt8(): int
    {
        $this->need(1);
        return ord($this->buf[$this->pos++]);
    }

    public function readInt8(): int
    {
        $v = $this->readUInt8();
        return $v > 0x7F ? $v - 0x100 : $v;
    }

    public function readUInt16(): int
    {
        $this->need(2);
        $v = unpack('n', substr($this->buf, $this->pos, 2))[1];
        $this->pos += 2;
        return $v;
    }

    public function readInt16(): int
    {
        $v = $this->readUInt16();
        return $v > 0x7FFF ? $v - 0x10000 : $v;
    }

    public function readUInt32(): int
    {
        $this->need(4);
        $v = unpack('N', substr($this->buf, $this->pos, 4))[1];
        $this->pos += 4;
        return $v;
    }

    public function readInt32(): int
    {
        $v = $this->readUInt32();
        return $v > 0x7FFFFFFF ? $v - 0x100000000 : $v;
    }

    public function readInt64(): int
    {
        $this->need(8);
        $v = unpack('J', substr($this->buf, $this->pos, 8))[1];
        $this->pos += 8;
        return $v;
    }

    public function readFloat(): float
    {
        $this->need(4);
        $v = unpack('G', substr($this->buf, $this->pos, 4))[1];
        $this->pos += 4;
        return (float)$v;
    }

    public function readDouble(): float
    {
        $this->need(8);
        $v = unpack('E', substr($this->buf, $this->pos, 8))[1];
        $this->pos += 8;
        return (float)$v;
    }

    public function readBytes(int $n): string
    {
        if ($n < 0) {
            throw new \RuntimeException('ByteReader: negative length ' . $n);
        }
        $this->need($n);
        $s = substr($this->buf, $this->pos, $n);
        $this->pos += $n;
        return $s;
    }

    public function readUtf(int $n): string
    {
        return $this->readBytes($n);
    }
}

/**
 * Big-endian binary writer for the SFS2X wire format.
 */
final class ByteWriter
{
    private string $buf = '';

    public function u8(int $v): self
    {
        $this->buf .= chr($v & 0xFF);
        return $this;
    }

    public function i8(int $v): self
    {
        return $this->u8($v);
    }

    public function u16(int $v): self
    {
        $this->buf .= pack('n', $v & 0xFFFF);
        return $this;
    }

    public function i16(int $v): self
    {
        return $this->u16($v);
    }

    public function u32(int $v): self
    {
        $this->buf .= pack('N', $v & 0xFFFFFFFF);
        return $this;
    }

    public function i32(int $v): self
    {
        return $this->u32($v);
    }

    public function i64(int $v): self
    {
        $this->buf .= pack('J', $v);
        return $this;
    }

    public function f32(float $v): self
    {
        $this->buf .= pack('G', $v);
        return $this;
    }

    public function f64(float $v): self
    {
        $this->buf .= pack('E', $v);
        return $this;
    }

    public function raw(string $s): self
    {
        $this->buf .= $s;
        return $this;
    }

    public function bytes(): string
    {
        return $this->buf;
    }

    public function length(): int
    {
        return strlen($this->buf);
    }
}
