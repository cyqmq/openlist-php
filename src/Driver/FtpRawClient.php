<?php

declare(strict_types=1);

namespace OpenList\Driver;

/**
 * Minimal raw FTP client over plain TCP sockets (no ext-ftp dependency).
 * Supports passive mode (EPSV/PASV), MLSD/LIST fallback, RETR with REST,
 * STOR, MKD, RMD, DELE, RNFR/RNTO, PWD/CWD and recursive delete.
 */
final class FtpRawClient
{
    /** @var resource|null */
    private $sock = null;
    private string $host = '';
    private int $port = 21;
    private string $encoding = '';
    private float $timeout = 30.0;

    public function __construct(string $host, int $port = 21, string $encoding = '', float $timeout = 30.0)
    {
        $this->host = $host;
        $this->port = $port;
        $this->encoding = $encoding;
        $this->timeout = $timeout;
    }

    /** @return array{0:string,1:int} */
    public static function parseAddress(string $address): array
    {
        $address = trim($address);
        if (str_contains($address, '://')) {
            $p = parse_url($address);
            $host = (string) ($p['host'] ?? '');
            $port = (int) ($p['port'] ?? 21);
            return [$host, $port > 0 ? $port : 21];
        }
        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $address, $m)) {
            return [$m[1], isset($m[2]) ? (int) $m[2] : 21];
        }
        if (str_contains($address, ':')) {
            $pos = strrpos($address, ':');
            $h = substr($address, 0, $pos);
            $p = substr($address, $pos + 1);
            if (ctype_digit($p)) {
                $port = (int) $p;
                return [$h, $port > 0 ? $port : 21];
            }
        }
        return [$address, 21];
    }

    public function connect(): void
    {
        $errno = 0;
        $errstr = '';
        $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 10);
        if ($sock === false) {
            throw new \RuntimeException('ftp dial ' . $this->host . ':' . $this->port . ' failed: ' . $errstr);
        }
        $this->sock = $sock;
        stream_set_timeout($this->sock, (int) $this->timeout);
        [$code, $text] = $this->readResponse();
        if ($code !== 220) {
            $this->close();
            throw new \RuntimeException('ftp greeting failed: ' . $code . ' ' . $text);
        }
    }

    public function login(string $username, string $password): void
    {
        [$code] = $this->command('USER ' . $username);
        if ($code === 331) {
            [$code, $text] = $this->command('PASS ' . $password);
            if ($code !== 230 && $code !== 202) {
                throw new \RuntimeException('ftp login failed: ' . $code . ' ' . $text);
            }
        } elseif ($code !== 230 && $code !== 202) {
            throw new \RuntimeException('ftp login failed: ' . $code);
        }
        [$code, $text] = $this->command('TYPE I');
        if ($code !== 200) {
            throw new \RuntimeException('ftp TYPE I failed: ' . $code . ' ' . $text);
        }
    }

    public function noop(): void
    {
        [$code, $text] = $this->command('NOOP');
        if ($code !== 200) {
            throw new \RuntimeException('ftp NOOP failed: ' . $code . ' ' . $text);
        }
    }

    public function close(): void
    {
        if (is_resource($this->sock)) {
            try {
                @fwrite($this->sock, "QUIT\r\n");
            } catch (\Throwable) {
            }
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    private function enc(string $s): string
    {
        if ($this->encoding === '' || strcasecmp($this->encoding, 'utf-8') === 0) {
            return $s;
        }
        $r = @iconv('UTF-8', $this->encoding . '//IGNORE', $s);
        return $r === false ? $s : $r;
    }

    private function dec(string $s): string
    {
        if ($this->encoding === '' || strcasecmp($this->encoding, 'utf-8') === 0) {
            return $s;
        }
        $r = @iconv($this->encoding, 'UTF-8//IGNORE', $s);
        return $r === false ? $s : $r;
    }

    private function ensure(): void
    {
        if (!is_resource($this->sock)) {
            throw new \RuntimeException('ftp not connected');
        }
    }

    /** @return array{0:int,1:string} */
    private function readResponse(): array
    {
        $this->ensure();
        $lines = [];
        $code = 0;
        while (true) {
            $line = fgets($this->sock);
            if ($line === false) {
                $meta = stream_get_meta_data($this->sock);
                $this->close();
                throw new \RuntimeException('ftp read failed' . (!empty($meta['timed_out']) ? ' (timeout)' : ''));
            }
            $line = rtrim($line, "\r\n");
            $lines[] = $line;
            if (preg_match('/^(\d{3})([ -])(.*)$/', $line, $m)) {
                $code = (int) $m[1];
                if ($m[2] === ' ') {
                    break;
                }
            }
        }
        return [$code, $this->dec(implode("\n", $lines))];
    }

    /** @return array{0:int,1:string} */
    private function command(string $cmd): array
    {
        $this->ensure();
        $data = $this->enc($cmd) . "\r\n";
        $n = @fwrite($this->sock, $data);
        if ($n === false || $n < strlen($data)) {
            throw new \RuntimeException('ftp write failed');
        }
        return $this->readResponse();
    }

    private static function expect(array $resp, array $codes, string $what): string
    {
        if (!in_array($resp[0], $codes, true)) {
            throw new \RuntimeException('ftp ' . $what . ' failed: ' . $resp[0] . ' ' . $resp[1]);
        }
        return $resp[1];
    }

    /** @return array{0:string,1:int} */
    private function enterPassive(): array
    {
        $resp = $this->command('EPSV');
        if ($resp[0] === 229 && preg_match('/\(\|\|\|(\d+)\|\)/', $resp[1], $m)) {
            return [$this->host, (int) $m[1]];
        }
        $resp = $this->command('PASV');
        if ($resp[0] === 227 && preg_match('/\((\d+),(\d+),(\d+),(\d+),(\d+),(\d+)\)/', $resp[1], $m)) {
            $ip = $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4];
            $port = ((int) $m[5]) * 256 + (int) $m[6];
            return [$ip, $port];
        }
        throw new \RuntimeException('ftp enter passive failed: ' . $resp[0] . ' ' . $resp[1]);
    }

    /** @return resource */
    private function openData()
    {
        [$host, $port] = $this->enterPassive();
        $errno = 0;
        $errstr = '';
        $data = @fsockopen($host, $port, $errno, $errstr, 15);
        if ($data === false) {
            throw new \RuntimeException('ftp data connection failed: ' . $errstr);
        }
        stream_set_timeout($data, (int) max($this->timeout, 60));
        return $data;
    }

    /**
     * @return array<int,array{name:string,dir:bool,size:int,modified:int}>
     */
    public function list(string $path): array
    {
        $data = $this->openData();
        $resp = $this->command('MLSD ' . $path);
        if ($resp[0] === 500 || $resp[0] === 502 || $resp[0] === 550 || $resp[0] === 501) {
            @fclose($data);
            // Drain any pending response; 550 etc. is final.
            $data = $this->openData();
            $resp = $this->command('LIST ' . $path);
            if ($resp[0] !== 150 && $resp[0] !== 125) {
                @fclose($data);
                throw new \RuntimeException('ftp LIST failed: ' . $resp[0] . ' ' . $resp[1]);
            }
            $raw = stream_get_contents($data);
            @fclose($data);
            $this->expect($this->readResponse(), [226, 250], 'LIST');
            return $this->parseList(is_string($raw) ? $raw : '');
        }
        if ($resp[0] !== 150 && $resp[0] !== 125) {
            @fclose($data);
            throw new \RuntimeException('ftp MLSD failed: ' . $resp[0] . ' ' . $resp[1]);
        }
        $raw = stream_get_contents($data);
        @fclose($data);
        $this->expect($this->readResponse(), [226, 250], 'MLSD');
        return $this->parseMlsd(is_string($raw) ? $raw : '');
    }

    /** @return array<int,array{name:string,dir:bool,size:int,modified:int}> */
    private function parseMlsd(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $sp = strpos($line, ' ');
            if ($sp === false) {
                continue;
            }
            $facts = substr($line, 0, $sp);
            $name = $this->dec(substr($line, $sp + 1));
            if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/')) {
                continue;
            }
            $map = [];
            foreach (explode(';', $facts) as $fact) {
                $kv = explode('=', $fact, 2);
                if (count($kv) === 2) {
                    $map[strtolower($kv[0])] = $kv[1];
                }
            }
            $type = strtolower($map['type'] ?? '');
            if ($type === 'cdir' || $type === 'pdir') {
                continue;
            }
            $isDir = $type === 'dir' || str_contains($type, 'dir');
            $size = isset($map['size']) && is_numeric($map['size']) ? (int) $map['size'] : 0;
            $modified = self::parseFtpTime((string) ($map['modify'] ?? ''));
            $out[] = ['name' => $name, 'dir' => $isDir, 'size' => $isDir ? 0 : $size, 'modified' => $modified];
        }
        return $out;
    }

    private static function parseFtpTime(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $s, $m)) {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':' . $m[6], new \DateTimeZone('UTC'));
            return $dt !== false ? $dt->getTimestamp() : 0;
        }
        $ts = strtotime($s);
        return $ts === false ? 0 : $ts;
    }

    /** @return array<int,array{name:string,dir:bool,size:int,modified:int}> */
    private function parseList(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            // Unix style: drwxr-xr-x 2 owner group 4096 Jan 01 12:00 name
            if (preg_match('/^([dl\-])([rwxstST\-]{9})\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+([A-Za-z]{3})\s+(\d{1,2})\s+(\d{1,2}:\d{2}|\d{4})\s+(.*)$/', $line, $m)) {
                $isDir = $m[1] === 'd';
                $size = (int) $m[3];
                $name = $this->dec($m[7]);
                if ($name === '.' || $name === '..' || str_contains($name, '/')) {
                    continue;
                }
                $year = str_contains($m[6], ':') ? (int) date('Y') : (int) $m[6];
                $timePart = str_contains($m[6], ':') ? $m[6] : '00:00';
                $timestamp = strtotime($m[4] . ' ' . $m[5] . ' ' . $year . ' ' . $timePart);
                $modified = $timestamp === false ? 0 : $timestamp;
                $out[] = ['name' => $name, 'dir' => $isDir, 'size' => $isDir ? 0 : $size, 'modified' => $modified];
                continue;
            }
            // DOS style: 01-01-24  12:00PM       <DIR>          name
            if (preg_match('/^(\d{2})-(\d{2})-(\d{2,4})\s+(\d{1,2}:\d{2}[AP]M)\s+(<DIR>|\d+)\s+(.*)$/i', $line, $m)) {
                $isDir = strtoupper($m[5]) === '<DIR>';
                $name = $this->dec($m[6]);
                if ($name === '.' || $name === '..' || str_contains($name, '/')) {
                    continue;
                }
                $ts = strtotime($m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4]);
                $out[] = ['name' => $name, 'dir' => $isDir, 'size' => $isDir ? 0 : (int) $m[5], 'modified' => $ts === false ? 0 : $ts];
            }
        }
        return $out;
    }

    public function currentDir(): string
    {
        $text = self::expect($this->command('PWD'), [257], 'PWD');
        if (preg_match('/"((?:[^"]|"")*)"/', $text, $m)) {
            return str_replace('""', '"', $m[1]);
        }
        return '';
    }

    public function changeDir(string $path): void
    {
        self::expect($this->command('CWD ' . $path), [250], 'CWD');
    }

    public function makeDir(string $path): void
    {
        self::expect($this->command('MKD ' . $path), [257, 250], 'MKD');
    }

    public function removeDir(string $path): void
    {
        self::expect($this->command('RMD ' . $path), [250], 'RMD');
    }

    public function delete(string $path): void
    {
        self::expect($this->command('DELE ' . $path), [250], 'DELE');
    }

    public function rename(string $from, string $to): void
    {
        self::expect($this->command('RNFR ' . $from), [350], 'RNFR');
        self::expect($this->command('RNTO ' . $to), [250], 'RNTO');
    }

    public function storFile(string $remotePath, string $localFile): void
    {
        $fh = @fopen($localFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $data = $this->openData();
            $resp = $this->command('STOR ' . $remotePath);
            if ($resp[0] !== 150 && $resp[0] !== 125) {
                @fclose($data);
                throw new \RuntimeException('ftp STOR failed: ' . $resp[0] . ' ' . $resp[1]);
            }
            while (!feof($fh)) {
                $chunk = fread($fh, 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    continue;
                }
                $written = 0;
                $len = strlen($chunk);
                while ($written < $len) {
                    $n = @fwrite($data, substr($chunk, $written));
                    if ($n === false || $n === 0) {
                        @fclose($data);
                        throw new \RuntimeException('ftp upload write failed');
                    }
                    $written += $n;
                }
            }
            @fclose($data);
            self::expect($this->readResponse(), [226, 250], 'STOR');
        } finally {
            @fclose($fh);
        }
    }

    /**
     * Download a byte range and emit it via callback.
     */
    public function retrieveRange(string $remotePath, int $start, int $length, callable $emit): void
    {
        if ($length === 0) {
            return;
        }
        if ($start > 0) {
            self::expect($this->command('REST ' . $start), [350], 'REST');
        }
        $data = $this->openData();
        $resp = $this->command('RETR ' . $remotePath);
        if ($resp[0] !== 150 && $resp[0] !== 125) {
            @fclose($data);
            throw new \RuntimeException('ftp RETR failed: ' . $resp[0] . ' ' . $resp[1]);
        }
        $remaining = $length;
        try {
            while (!feof($data)) {
                if ($remaining === 0) {
                    break;
                }
                $want = $remaining < 0 ? 65536 : min(65536, $remaining);
                $chunk = fread($data, $want);
                if ($chunk === false) {
                    throw new \RuntimeException('ftp download read failed');
                }
                if ($chunk === '') {
                    $meta = stream_get_meta_data($data);
                    if (!empty($meta['timed_out']) || feof($data)) {
                        break;
                    }
                    continue;
                }
                $emit($chunk);
                if ($remaining > 0) {
                    $remaining -= strlen($chunk);
                }
            }
        } finally {
            @fclose($data);
        }
        // The caller owns this client and closes it after the range is read.
    }

    /** Recursively delete a remote directory. */
    public function removeDirRecursive(string $path): void
    {
        foreach ($this->list($path) as $entry) {
            $child = rtrim($path, '/') . '/' . $entry['name'];
            if ($entry['dir']) {
                $this->removeDirRecursive($child);
            } else {
                $this->delete($child);
            }
        }
        $this->removeDir($path);
    }
}
