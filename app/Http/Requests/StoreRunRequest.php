<?php

namespace App\Http\Requests;

use App\Enums\RunType;
use App\Runs\RunRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreRunRequest extends FormRequest
{
    /** Batas ukuran params (JSON) agar processing_runs.params tetap kecil. */
    public const MAX_PARAMS_BYTES = 16 * 1024;

    public function authorize(): bool
    {
        return true; // otorisasi lewat middleware can:update,project
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'type' => ['required', 'string', Rule::enum(RunType::class)],
            'params' => ['sometimes', 'array'],
        ];

        $type = RunType::tryFrom((string) $this->input('type'));
        $registry = app(RunRegistry::class);
        if ($type !== null && $registry->has($type)) {
            foreach ($registry->handler($type)::rules() as $field => $rule) {
                $rules["params.{$field}"] = $rule;
            }
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'type.*' => __('runs.errors.run_type_unsupported'),
            'params.*' => __('runs.errors.invalid_params'),
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            $params = $this->input('params', []);
            if (is_array($params) && strlen((string) json_encode($params)) > self::MAX_PARAMS_BYTES) {
                $validator->errors()->add('params', __('runs.errors.invalid_params'));
            }
        }];
    }

    public function runType(): RunType
    {
        return RunType::from((string) $this->validated('type'));
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        /** @var array<string, mixed> */
        return (array) ($this->validated('params') ?? []);
    }
}
