<?php

declare(strict_types=1);

namespace OpenList\Fs;

use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of internal/model/object.go + model.Obj helpers.
 */
final class Obj
{
    public string $name = '';
    public int $size = 0;
    public bool $isDir = false;
    public int $modified = 0;
    public int $created = 0;
    /** Driver-specific opaque identifier / path. */
    public string $id = '';
    /** Original path reported by the driver (mainly informational). */
    public string $path = '';
    /** @var array<string,string> e.g. ["md5" => "..."] */
    public array $hashInfo = [];
    public string $thumb = '';
    public string $url = '';
    public string $provider = '';
    /** @var array{total_space:int,used_space:int,free_space:int}|null */
    public ?array $details = null;

    public static function dir(string $name, int $modified = 0, int $created = 0): self
    {
        $o = new self();
        $o->name = $name;
        $o->isDir = true;
        $o->modified = $modified;
        $o->created = $created ?: $modified;
        return $o;
    }

    public static function file(string $name, int $size, int $modified = 0, int $created = 0): self
    {
        $o = new self();
        $o->name = $name;
        $o->size = $size;
        $o->modified = $modified;
        $o->created = $created ?: $modified;
        return $o;
    }

    /** Port of ObjResp / toObjsResp for a single object. */
    public function toResp(string $parent, string $sign = '', bool $withDetails = false): array
    {
        $resp = [
            'name' => $this->name,
            'size' => $this->size,
            'is_dir' => $this->isDir,
            'modified' => Util::rfc3339($this->modified),
            'created' => Util::rfc3339($this->created ?: $this->modified),
            'sign' => $sign,
            'thumb' => $this->thumb,
            'type' => Types::objType($this->name, $this->isDir),
            'hashinfo' => self::hashInfoString($this->hashInfo),
            'hash_info' => $this->hashInfo === [] ? new \stdClass() : $this->hashInfo,
        ];
        if ($withDetails && $this->details !== null) {
            $resp['mount_details'] = $this->details;
        }
        return $resp;
    }

    public static function hashInfoString(array $hashInfo): string
    {
        $parts = [];
        foreach ($hashInfo as $algo => $val) {
            if ($val !== '' && $val !== null) {
                $parts[] = $algo . ':' . $val;
            }
        }
        return implode("\n", $parts);
    }
}
