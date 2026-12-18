<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AlertRule;
use App\Models\ScheduledReport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Отчёт по расписанию: запрос (показатели, разрез, отбор, период), частота, время и каналы.
 */
final class ScheduledReportStoreRequest extends FormRequest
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
            'measures' => ['required', 'array', 'min:1', 'max:4'],
            'measures.*' => ['string', 'max:64'],
            'dimension' => ['nullable', 'string', 'max:64'],
            'period' => ['nullable', 'string', 'max:32'],
            'store' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'frequency' => ['required', Rule::in([ScheduledReport::FREQUENCY_DAILY, ScheduledReport::FREQUENCY_WEEKLY, ScheduledReport::FREQUENCY_MONTHLY])],
            'run_time' => ['required', 'date_format:H:i'],
            'weekday' => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:1,7'],
            'month_day' => ['nullable', 'required_if:frequency,monthly', 'integer', 'between:1,28'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', Rule::in([AlertRule::CHANNEL_IN_APP, AlertRule::CHANNEL_MAIL])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Назовите отчёт.',
            'name.max' => 'Название слишком длинное: не больше 160 знаков.',
            'measures.required' => 'Выберите хотя бы один показатель.',
            'measures.min' => 'Выберите хотя бы один показатель.',
            'measures.max' => 'В одном отчёте не больше четырёх показателей.',
            'limit.min' => 'Число строк — от 1 до 200.',
            'limit.max' => 'Число строк — от 1 до 200.',
            'frequency.required' => 'Выберите, как часто присылать отчёт.',
            'frequency.in' => 'Выберите частоту из списка.',
            'run_time.required' => 'Укажите время отправки.',
            'run_time.date_format' => 'Время указывается как ЧЧ:ММ, например 08:00.',
            'weekday.required_if' => 'Выберите день недели.',
            'weekday.between' => 'День недели — от понедельника до воскресенья.',
            'month_day.required_if' => 'Укажите день месяца.',
            'month_day.between' => 'День месяца — от 1 до 28 (так отчёт приходит в каждом месяце).',
            'channels.required' => 'Выберите хотя бы один способ доставки.',
            'channels.min' => 'Выберите хотя бы один способ доставки.',
            'channels.*.in' => 'Неизвестный способ доставки.',
        ];
    }
}
