<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class DevelopmentBrief
{
    public const TASKS = ['feature' => '功能新增', 'fix' => '問題修正', 'verification' => '驗證'];

    public const STATES = ['draft' => '整理中', 'clarification_needed' => '待釐清', 'ready' => '可交付 Agent'];

    public const TEXT = ['goal' => '開發目標', 'deliverable' => '交付物', 'current_behavior' => '現況或重現情境',
        'expected_behavior' => '預期行為', 'scope_and_rules' => '實作範圍與規則'];

    public const TARGET = ['system' => '系統／測試環境', 'repo' => '程式庫', 'entry' => '模組、頁面或 API'];

    public const CASE_FIELDS = ['given' => '前提', 'when' => '操作', 'then' => '預期結果'];

    public const QUESTION_FIELDS = ['question' => '待決問題', 'asked_to' => '答覆窗口', 'answer' => '採用答案', 'source' => '答案來源', 'defer_reason' => '可延後的原因'];

    public const ANSWERS = ['open' => '未回答', 'answered' => '已回答'];

    public static function emptyPayload(): array
    {
        return ['task_type' => null, ...array_fill_keys(array_keys(self::TEXT), null),
            'target' => array_fill_keys(array_keys(self::TARGET), null), 'acceptance_cases' => [],
            'questions' => [], 'references' => [], 'reference_notes' => null];
    }

    public static function normalize(array $data): array
    {
        $payload = array_replace(self::emptyPayload(), Arr::only($data, array_keys(self::emptyPayload())));
        $payload['target'] = array_replace(self::emptyPayload()['target'], $payload['target'] ?? []);
        $payload['acceptance_cases'] = array_map(fn ($case) => array_replace(
            ['id' => null] + array_fill_keys(array_keys(self::CASE_FIELDS), null), $case
        ), $payload['acceptance_cases']);
        $payload['questions'] = array_map(fn ($q) => array_replace(
            ['id' => null, 'status' => 'open', 'blocking' => true] + array_fill_keys(array_keys(self::QUESTION_FIELDS), null),
            $q, ['blocking' => (bool) $q['blocking']]
        ), $payload['questions']);

        return $payload;
    }

    private static function blocked(array $questions): bool
    {
        return collect($questions)->contains(fn ($q) => $q['blocking'] && $q['status'] === 'open');
    }

    private static function validateReady(array $p): void
    {
        $errors = [];
        foreach (['task_type' => '任務類型'] + self::TEXT as $key => $label) {
            if (blank($p[$key])) {
                $errors[$key] = "交付前請填寫{$label}。";
            }
        }
        foreach (self::TARGET as $key => $label) {
            if (blank($p['target'][$key]) && ! ($key === 'repo' && $p['task_type'] === 'verification')) {
                $errors['target.'.$key] = "交付前請填寫{$label}。";
            }
        }
        foreach (['goal', 'deliverable', 'expected_behavior'] as $key) {
            if (preg_match('/^(?:[\d\s.\/-]+|(?:請)?參考會議(?:紀錄)?|待補|待確認)$/u', $p[$key] ?? '')) {
                $errors[$key] = self::TEXT[$key].'需要具體說明。';
            }
        }
        if (! $p['acceptance_cases']) {
            $errors['acceptance_cases'] = '至少需要一條驗收案例。';
        }
        foreach ($p['acceptance_cases'] as $i => $case) {
            foreach (self::CASE_FIELDS as $key => $label) {
                if (blank($case[$key])) {
                    $errors["acceptance_cases.$i.$key"] = "{$case['id']}：請填寫{$label}。";
                }
            }
        }
        foreach ($p['questions'] as $i => $q) {
            if (blank($q['question']) || blank($q['asked_to'])) {
                $errors["questions.$i"] = "{$q['id']}：請填寫問題與答覆窗口。";
            }
            if ($q['status'] === 'open' && ($q['blocking'] || blank($q['defer_reason']))) {
                $errors["questions.$i.status"] = "{$q['id']}：先解決阻擋問題，或說明此題可延後的原因。";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function next(array $payload, ?array $previous, bool $confirm, User $actor): array
    {
        if ($confirm) {
            self::validateReady($payload);
        }
        $same = $previous && self::normalize($previous) === $payload;
        if ($previous && $previous['state'] === 'ready' && $confirm && ! $same) {
            throw ValidationException::withMessages(['intent' => '已確認版本有變更，請先儲存修訂，再確認新版。']);
        }
        if ($same && (! $confirm || $previous['state'] === 'ready')) {
            return $previous;
        }
        $now = now()->toIso8601String();

        return $payload + ['revision' => ($previous['revision'] ?? 0) + 1,
            'state' => $confirm ? 'ready' : (self::blocked($payload['questions']) ? 'clarification_needed' : 'draft'),
            'updated_by' => $actor->name, 'updated_at' => $now,
            'confirmed_by' => $confirm ? $actor->name : null, 'confirmed_at' => $confirm ? $now : null];
    }

    public static function handedOver(array $brief, User $actor): array
    {
        $brief['revision']++;
        $brief['state'] = self::blocked($brief['questions']) ? 'clarification_needed' : 'draft';
        $brief['confirmed_by'] = $brief['confirmed_at'] = null;
        $brief['updated_by'] = $actor->name;
        $brief['updated_at'] = now()->toIso8601String();

        return $brief;
    }
}
