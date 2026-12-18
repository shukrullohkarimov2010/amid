<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Новый виджет из формы дашборда: простые поля, из которых собирается спецификация запроса.
 * Допустимость показателя, разреза, периода и отбора проверяет WidgetSpec.
 */
final class DashboardWidgetStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:160'],
            'measures' => ['required', 'array', 'min:1', 'max:4'],
            'measures.*' => ['string', 'max:64'],
            'dimension' => ['nullable', 'string', 'max:64'],
            'period' => ['nullable', 'string', 'max:32'],
            'store' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'chart_type' => ['nullable', 'string', 'max:16'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'measures.required' => 'Выберите показатель.',
            'measures.min' => 'Выберите показатель.',
            'measures.max' => 'В одном виджете не больше четырёх показателей.',
            'limit.integer' => 'Число строк должно быть целым числом.',
            'limit.min' => 'Число строк — от 1 до 200.',
            'limit.max' => 'Число строк — от 1 до 200.',
            'title.max' => 'Заголовок слишком длинный: не больше 160 знаков.',
        ];
    }
}
