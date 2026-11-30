<?php

namespace App\Http\Requests;

use App\Support\DevelopmentBrief as Brief;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class DevelopmentBriefRequest extends FormRequest
{
    public function rules(): array
    {
        $text = ['nullable', 'string', 'max:5000'];
        $id = ['required', 'string', 'max:30', 'alpha_dash:ascii', 'distinct:strict'];
        $rules = [
            'intent' => ['required', Rule::in(['save', 'confirm'])], 'revision' => ['required', 'integer', 'min:0'],
            'task_type' => ['nullable', Rule::in(array_keys(Brief::TASKS))],
            'target' => ['sometimes', 'array:'.implode(',', array_keys(Brief::TARGET))],
            'acceptance_cases' => ['sometimes', 'array', 'list', 'max:50'],
            'acceptance_cases.*' => ['array:id,'.implode(',', array_keys(Brief::CASE_FIELDS))], 'acceptance_cases.*.id' => $id,
            'questions' => ['sometimes', 'array', 'list', 'max:50'],
            'questions.*' => ['array:id,status,blocking,'.implode(',', array_keys(Brief::QUESTION_FIELDS))],
            'questions.*.id' => $id, 'questions.*.status' => ['required', Rule::in(array_keys(Brief::ANSWERS))],
            'questions.*.blocking' => ['required', 'boolean'],
            'references' => ['sometimes', 'array', 'list', 'max:100'], 'references.*' => ['required', 'string', 'max:80', 'distinct:strict'],
            'reference_notes' => $text,
        ];
        foreach (['' => Brief::TEXT, 'target.' => Brief::TARGET, 'acceptance_cases.*.' => Brief::CASE_FIELDS,
            'questions.*.' => Brief::QUESTION_FIELDS] as $prefix => $fields) {
            foreach (array_keys($fields) as $field) {
                $rules[$prefix.$field] = $text;
            }
        }

        return $rules;
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach (Arr::dot(Arr::only($this->all(), array_keys(Brief::emptyPayload()))) as $key => $value) {
                if (is_string($value) && preg_match('~(?:cits_[a-z0-9]{32,}|-----BEGIN [A-Z ]*PRIVATE KEY-----|(?:^|/)(?:tickets|issues|attachments|meetings)/\d+\b)~i', $value)) {
                    $validator->errors()->add($key, '請移除權杖、私鑰或直接的 CITS 明細連結；可見資料請從參考來源選取。');
                }
            }
            if (preg_match('~(?:https?://|www\.)~i', (string) $this->input('reference_notes'))) {
                $validator->errors()->add('reference_notes', '手動來源僅填名稱；連結請由可見來源選取。');
            }
            foreach ($this->input('questions', []) as $i => $question) {
                if ($question['status'] === 'answered' && (blank($question['answer'] ?? null) || blank($question['source'] ?? null))) {
                    $validator->errors()->add("questions.$i.answer", '標記已回答時，請填寫採用答案與來源。');
                }
            }
        }];
    }
}
