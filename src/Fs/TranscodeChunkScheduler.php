<?php

declare(strict_types=1);

namespace OpenList\Fs;

/**
 * Pure chunk scheduling math/selection helpers for transcode HLS chunk mode.
 *
 * Mirrors the chunk metadata and LRU/prefetch decisions of the Go
 * ChunkManager (internal/transcode/chunk_manager.go) without performing any
 * process or I/O work, so it can be unit-tested and reused by the CLI worker
 * and the web service.
 */
final class TranscodeChunkScheduler
{
    /** Prefetch starts the next chunk once >= 3/4 of the current chunk is ready. */
    public const PREFETCH_RATIO_NUM = 3;
    public const PREFETCH_RATIO_DEN = 4;

    /**
     * Normalize chunk duration to a positive multiple of segment duration.
     */
    public static function normalizeChunkDuration(int $chunkDur, int $segDur): int
    {
        $segDur = max(1, $segDur);
        $chunkDur = max(0, $chunkDur);
        if ($chunkDur < $segDur) {
            return $segDur;
        }
        $chunkDur = intdiv($chunkDur, $segDur) * $segDur;
        return max($segDur, $chunkDur);
    }

    /**
     * Number of segments needed to cover the total duration.
     */
    public static function totalSegments(float $duration, int $segDur): int
    {
        $segDur = max(1, $segDur);
        if ($duration <= 0) {
            return 0;
        }
        $total = (int) floor($duration / $segDur);
        if ($duration - $total * $segDur > 1e-6) {
            $total++;
        }
        return max(0, $total);
    }

    /**
     * Build the full chunk metadata list for a media duration.
     *
     * Each chunk: index, start_seq, end_seq (exclusive), start_time (seconds),
     * duration (seconds).
     *
     * @return array<int,array{index:int,start_seq:int,end_seq:int,start_time:float,duration:float}>
     */
    public static function buildChunks(float $duration, int $segDur, int $chunkDur): array
    {
        $segDur = max(1, $segDur);
        $chunkDur = self::normalizeChunkDuration($chunkDur, $segDur);
        $segsPerChunk = max(1, intdiv($chunkDur, $segDur));
        $totalSegs = self::totalSegments($duration, $segDur);
        if ($totalSegs <= 0) {
            return [];
        }
        $chunkCount = intdiv($totalSegs, $segsPerChunk);
        if ($totalSegs % $segsPerChunk > 0) {
            $chunkCount++;
        }
        $chunks = [];
        for ($i = 0; $i < $chunkCount; $i++) {
            $startSeq = $i * $segsPerChunk;
            $endSeq = min($totalSegs, $startSeq + $segsPerChunk);
            $startTime = (float) ($startSeq * $segDur);
            $dur = (float) (($endSeq - $startSeq) * $segDur);
            if ($i === $chunkCount - 1) {
                $realDur = $duration - $startTime;
                if ($realDur > 0 && $realDur < $dur) {
                    $dur = $realDur;
                }
            }
            $chunks[] = [
                'index' => $i,
                'start_seq' => $startSeq,
                'end_seq' => $endSeq,
                'start_time' => $startTime,
                'duration' => $dur,
            ];
        }
        return $chunks;
    }

    /**
     * Find chunk index covering a segment sequence, or -1 if out of range.
     *
     * @param array<int,array<string,mixed>> $chunks
     */
    public static function findChunkBySeq(array $chunks, int $seq): int
    {
        foreach ($chunks as $idx => $c) {
            $start = (int) ($c['start_seq'] ?? 0);
            $end = (int) ($c['end_seq'] ?? 0);
            if ($seq >= $start && $seq < $end) {
                return (int) ($c['index'] ?? $idx);
            }
        }
        return -1;
    }

    /**
     * Choose the least-recently-accessed running chunk (excluding $forIndex)
     * to evict when the concurrency limit is reached.
     *
     * @param array<int,array<string,mixed>> $chunks
     */
    public static function chooseEviction(array $chunks, int $forIndex): ?int
    {
        $candidate = null;
        $oldest = null;
        foreach ($chunks as $idx => $c) {
            $index = (int) ($c['index'] ?? $idx);
            if ($index === $forIndex || ($c['state'] ?? '') !== 'running') {
                continue;
            }
            $last = (float) ($c['last_access'] ?? 0.0);
            if ($candidate === null || $last < $oldest || ($last === $oldest && $index < $candidate)) {
                $candidate = $index;
                $oldest = $last;
            }
        }
        return $candidate;
    }

    /**
     * Whether a chunk is near its end and should prefetch the next chunk.
     */
    public static function nearEnd(int $readySegments, int $totalSegments): bool
    {
        if ($totalSegments <= 0) {
            return false;
        }
        return $readySegments * self::PREFETCH_RATIO_DEN >= $totalSegments * self::PREFETCH_RATIO_NUM;
    }

    /**
     * Count uploaded/ready segments in [start, end).
     *
     * @param array<int,bool> $uploaded
     */
    public static function countReadyInRange(array $uploaded, int $start, int $end): int
    {
        $count = 0;
        for ($seq = $start; $seq < $end; $seq++) {
            if (!empty($uploaded[$seq])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Lowest-index chunk that still needs to run (idle or killed).
     *
     * @param array<int,array<string,mixed>> $chunks
     */
    public static function lowestPendingChunk(array $chunks): ?int
    {
        $candidate = null;
        foreach ($chunks as $idx => $c) {
            $state = (string) ($c['state'] ?? 'idle');
            if ($state !== 'idle' && $state !== 'killed') {
                continue;
            }
            $index = (int) ($c['index'] ?? $idx);
            if ($candidate === null || $index < $candidate) {
                $candidate = $index;
            }
        }
        return $candidate;
    }

    /**
     * Whether all chunks have completed successfully.
     *
     * @param array<int,array<string,mixed>> $chunks
     */
    public static function allDone(array $chunks): bool
    {
        if ($chunks === []) {
            return false;
        }
        foreach ($chunks as $c) {
            if (($c['state'] ?? '') !== 'done') {
                return false;
            }
        }
        return true;
    }
}
