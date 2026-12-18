<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AlertRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Правило оповещения: показатель, отбор, период, оператор, порог, расписание, каналы.
 */
final class AlertRuleStoreRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:160'],
            'measure' => ['required', 'string', 'max:64'],
            'period' => ['nullable', 'string', 'max:32'],
            'store' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'operator' => ['required', Rule::in(AlertRule::OPERATORS)],
            'threshold' => ['required', 'numeric', 'between:-1000000000000,1000000000000'],
            'schedule_kind' => ['required', Rule::in([AlertRule::SCHEDULE_HOURLY, AlertRule::SCHEDULE_DAILY, AlertRule::SCHEDULE_WEEKDAYS])],
            'schedule_time' => ['nullable', 'required_unless:schedule_kind,hourly', 'date_format:H:i'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', Rule::in([AlertRule::CHANNEL_IN_APP, AlertRule::CHANNEL_MAIL])],
            'cooldown_minutes' => ['nullable', 'integer', 'min:5', 'max:43200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Назовите правило.',
            'name.max' => 'Название слишком длинное: не больше 160 знаков.',
            'measure.required' => 'Выберите показатель.',
            'operator.required' => 'Выберите условие сравнения.',
            'operator.in' => 'Выберите условие сравнения из списка.',
            'threshold.required' => 'Укажите порог.',
            'threshold.numeric' => 'Порог должен быть числом.',
            'threshold.between' => 'Порог слишком велик.',
            'schedule_kind.required' => 'Выберите расписание проверки.',
            'schedule_kind.in' => 'Выберите расписание проверки из списка.',
            'schedule_time.required_unless' => 'Укажите время проверки.',
            'schedule_time.date_format' => 'Время указывается как ЧЧ:ММ, например 09:00.',
            'channels.required' => 'Выберите хотя бы один способ оповещения.',
            'channels.min' => 'Выберите хотя бы один способ оповещения.',
            'channels.*.in' => 'Неизвестный способ оповещения.',
            'cooldown_minutes.min' => 'Пауза между повторами — не меньше 5 минут.',
            'cooldown_minutes.max' => 'Пауза между повторами — не больше 30 суток.',
        ];
    }
}
