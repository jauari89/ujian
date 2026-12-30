<?php

namespace App\Support;

use App\Models\Question;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ExamRandomizer
{
    public static function questionFingerprint(Question $question): string
    {
        $text = mb_strtolower(preg_replace('/\s+/u', ' ', trim($question->question_text)));

        return hash('sha256', ($question->question_type ?? 'multiple_choice')."\0".$text);
    }

    /** Select an unused combination. Persist the returned IDs on the attempt. */
    public static function selectIds(Collection $questions, array $selection, int $examId, int $userId, array $previousSets): array
    {
        $pools = [];
        foreach (['multiple_choice', 'true_false', 'hots'] as $type) {
            $count = (int) ($selection[$type] ?? 0);
            $ids = $questions->filter(fn ($q) => ($q->question_type ?? 'multiple_choice') === $type)->pluck('id')->all();
            sort($ids, SORT_NUMERIC);
            if ($count > count($ids)) {
                throw ValidationException::withMessages(['exam' => "Kumpulan soal {$type} tidak cukup untuk peserta ini."]);
            }
            $pools[] = ['ids' => $ids, 'count' => $count];
        }
        if (array_sum(array_column($pools, 'count')) === 0) {
            throw ValidationException::withMessages(['exam' => 'Jumlah soal per mahasiswa belum diatur.']);
        }
        $used = [];
        foreach ($previousSets as $set) {
            $used[self::signature($set)] = true;
        }
        for ($nonce = 0; $nonce < 128; $nonce++) {
            $chosen = [];
            foreach ($pools as $index => $pool) {
                $ids = self::rank($pool['ids'], "sample:{$examId}:{$userId}:{$nonce}:{$index}");
                $chosen = [...$chosen, ...array_slice($ids, 0, $pool['count'])];
            }
            if (!isset($used[self::signature($chosen)])) {
                return $chosen;
            }
        }
        // A small, nearly exhausted pool must not fail merely because retries collide.
        // At most previous unique sets + 1 candidates precede the first unused set.
        foreach (self::selectionCombinations($pools) as $chosen) {
            if (!isset($used[self::signature($chosen)])) {
                return $chosen;
            }
        }

        throw ValidationException::withMessages(['exam' => 'Semua kombinasi soal sudah digunakan. Hubungi dosen untuk menambah kumpulan soal.']);
    }

    public static function optionOrder(Question $question, int $examId, int $userId, array $previousOrders): array
    {
        $keys = $question->multipleChoiceOptionKeys();
        $permutations = self::permutations($keys);
        $seed = "options:{$examId}:{$userId}:{$question->id}";
        $ranked = array_map(fn ($order) => ['order' => $order, 'rank' => self::digest($seed.':'.implode(',', $order))], $permutations);
        usort($ranked, fn ($a, $b) => strcmp($a['rank'], $b['rank']));
        $permutations = array_column($ranked, 'order');
        $used = array_fill_keys(array_map(fn ($order) => implode(',', array_values($order)), $previousOrders), true);
        $chosen = $permutations[0];
        foreach ($permutations as $permutation) {
            if (!isset($used[implode(',', $permutation)])) {
                $chosen = $permutation;
                break;
            }
        }

        return array_combine(array_slice(['a', 'b', 'c', 'd', 'e'], 0, count($keys)), $chosen);
    }

    private static function digest(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private static function rank(array $ids, string $seed): array
    {
        $ranks = [];
        foreach ($ids as $id) {
            $ranks[$id] = self::digest($seed.':'.$id);
        }
        usort($ids, fn ($a, $b) => strcmp($ranks[$a], $ranks[$b]) ?: ($a <=> $b));

        return $ids;
    }

    private static function signature(array $ids): string
    {
        sort($ids, SORT_NUMERIC);

        return hash('sha256', implode(',', $ids));
    }

    private static function permutations(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }
        $result = [];
        foreach ($items as $index => $item) {
            $rest = $items;
            array_splice($rest, $index, 1);
            foreach (self::permutations($rest) as $tail) {
                $result[] = [$item, ...$tail];
            }
        }

        return $result;
    }

    private static function combinations(array $ids, int $count, int $offset = 0, array $prefix = []): \Generator
    {
        if ($count === 0) {
            yield $prefix;
            return;
        }
        for ($i = $offset; $i <= count($ids) - $count; $i++) {
            yield from self::combinations($ids, $count - 1, $i + 1, [...$prefix, $ids[$i]]);
        }
    }

    private static function selectionCombinations(array $pools, int $index = 0, array $prefix = []): \Generator
    {
        if ($index === count($pools)) {
            yield $prefix;
            return;
        }
        foreach (self::combinations($pools[$index]['ids'], $pools[$index]['count']) as $ids) {
            yield from self::selectionCombinations($pools, $index + 1, [...$prefix, ...$ids]);
        }
    }
}
