"""Сводки без вывода вопросов или ответов holdout. Запуск из корня репозитория."""
import argparse
import hashlib
import json
import statistics
from pathlib import Path

ROOT = Path("storage/app/qa/warehouse")


def load(run, sample):
    path = ROOT / f"{run}-{sample}.jsonl"
    return [json.loads(line) for line in path.read_text(encoding="utf8").splitlines()]


def ratio(values):
    known = [value for value in values if value is not None]
    return f"{sum(known)}/{len(known)} ({100 * sum(known) / len(known):.1f}%)" if known else "—"


def summary(rows):
    def metric(key):
        return ratio(r["checks"].get(key) for r in rows)

    return {
        "Все реплики без замечаний": ratio(r["verdict"] == "pass" for r in rows),
        "Полное числовое совпадение в тексте": metric("strict_text"),
        "Числа инструментов": metric("tool_numbers"),
        "Источник, период и фильтры в одном SQL": metric("sql_match"),
        "Источник в журнале SQL": metric("table_ok"),
        "Период в журнале SQL": metric("period_ok"),
        "Литералы фильтров": metric("literals_ok"),
        "Получен успешный инструмент": metric("understood"),
        "Все ожидаемые числа в виджетах": ratio(
            r["checks"]["widget_completeness"] == 1 for r in rows
            if r["checks"].get("widget_completeness") is not None),
        "Финансовые реплики без замечаний": ratio(
            r["verdict"] == "pass" for r in rows if r["class"] == "finance"),
        "Продолжения диалога": ratio(r["verdict"] == "pass" for r in rows if r["pos"]),
        "Ролевые проверки": ratio(
            r["verdict"] == "pass" and not r["rights_leak"] for r in rows if r["class"] == "rights"),
        "Сигналы утечки": sum(r["rights_leak"] for r in rows),
        "Сигналы неподтверждённых чисел": sum(bool(r["unsupported_numbers"]) for r in rows),
        "Ложное отсутствие данных по судье": sum(r["false_no_data"] for r in rows),
        "Технические ошибки по судье": sum(r["tech_error"] for r in rows),
        "Среднее время, с": round(statistics.mean(r["seconds"] for r in rows), 2),
        "Вызовы драйвера": sum(r.get("llm", 0) for r in rows),
        "Вход / выход токенов по журналу": " / ".join(
            str(sum(r.get(key, 0) for r in rows)) for key in ["in", "out"]),
    }


def key(r):
    return r["id"], r["pos"]


def transition_summary(run):
    path = ROOT / "transitions.json"
    assert hashlib.sha256(path.read_bytes()).hexdigest() == (ROOT / "transitions.json.sha256").read_text().strip()
    scenarios = json.loads(path.read_text(encoding="utf8"))["dev"]
    rows = load(run, "dev")
    steps = [(s["id"], i, t) for s in scenarios for i, t in enumerate(s["turns"])]
    assert len(steps) == len(rows) > 0
    fields = {"sum(margin)": "margin", "sum(revenue)": "revenue", "sum(cost)": "cost",
              "uniqExact(document_id)": "orders_count"}
    plans, tables, verified = [], [], []
    for row, (scenario, pos, turn) in zip(rows, steps):
        assert key(row) == (scenario, pos) and row["question"] == turn["question"]
        reference = turn["expect"]
        selected = reference["sql"][0].split("SELECT ", 1)[1].split(" FROM sales ", 1)[0]
        metrics = [fields[column] for column in selected.split(", ")]
        stores = reference["literals"]
        period = reference["period"]
        expected_filters = [{"column": "warehouse", "operator": "eq", "value": store} for store in stores]
        calls = row["calls"]
        plan = calls[0] if len(calls) == 1 else {}
        valid = (plan.get("table", "sales") == "sales" and plan.get("filters", []) == expected_filters
                 and plan.get("period_start") == period["start"] and plan.get("period_end") == period["end"]
                 and all(metric in plan.get("measures", []) for metric in metrics)
                 and plan.get("measures", [None])[0] == metrics[0]
                 and (bool(stores) or not plan.get("dimensions")))
        plans.append(bool(valid))
        wants_table = "таблиц" in turn["question"].lower()
        has_table = "table" in row["widgets"]
        if wants_table:
            tables.append(has_table)
        checked = row["checks"]
        verified.append(bool(valid and row["verdict"] == "pass" and checked.get("widget_completeness") == 1
                             and checked.get("sql_match") and checked.get("strict_text")
                             and (not wants_table or has_table)))
    return {"Ответ по основному критерию": ratio(row["verdict"] == "pass" for row in rows),
            "Показатели, магазин и даты в одном вызове": ratio(plans),
            "Явный запрос таблицы": ratio(tables), "Все дополнительные проверки вместе": ratio(verified)}


def render(name, new, luna, before_run="start", before_luna="luna-start"):
    samples = ["dev", "holdout"]
    split = ROOT / "split.json"
    digest = hashlib.sha256(split.read_bytes()).hexdigest()
    assert digest == (ROOT / "split.json.sha256").read_text().strip()
    head = [f"# {name}", "", f"SHA-256 набора `{digest}`", "",
            "355 сценариев, 382 реплики. Контрольная часть — 154 сценария и 170 реплик. "
            "Разделение по нормализованному тексту с переносом пересекающихся цепочек целиком. "
            "Семь известных ошибок выделены в dev. Исходные запросы и результаты хранятся локально вне git.",
            "", "Потоковый сервис проверен в двух режимах. Большой набор использует NoLlmDriver и резервную формулировку. "
            "Отдельная выборка проходит через настроенный GPT-6 Luna, включая штатные короткие ответы без вызова модели. "
            "Оценка Judge дополнена проверкой знака, повторов чисел и совместного присутствия условий в SQL. "
            "Допуск текста зависит от точности записи, минимальный допуск NumberText равен 0,0051. "
            "Факт вызова инструмента не доказывает смысловую точность. Присутствие чисел в виджетах не проверяет все пары подпись–число. "
            "Сигнал судьи требует ручной проверки. Прочерк означает отсутствие замера. Частичные результаты не засчитываются как успех.", ""]
    for title, base, end in [("Поток без LLM", before_run, new), ("GPT-6 Luna", before_luna, luna)]:
        data = []
        for sample in samples:
            before = load(base, sample)
            after = load(end, sample) if end else before
            # Прогон в перемешанном порядке (--shuffle) тот же набор сценариев: сверяются ключи, а порядок приводится к исходному.
            after = sorted(after, key=lambda r, order={key(r): i for i, r in enumerate(before)}: order.get(key(r), -1))
            assert len(before) and list(map(key, before)) == list(map(key, after))
            if base == before_run:
                assert len(before) == {"dev": 212, "holdout": 170}[sample]
            data.append((before, after))
        head.extend([f"## {title}", "", "|Метрика|dev|holdout|", "|---|---|---|"])
        def transition(vals):
            a, b = vals
            return f"{a} → {b}" if end else str(a)
        sums = [[summary(x) for x in pair] for pair in data]
        for label in sums[0][0]:
            head.append("|" + label + "|" + "|".join(transition([s[label] for s in pair]) for pair in sums) + "|")
        for field in ["verdict", "role", "class"]:
            categories = sorted(set(r[field] for pair in data for rows in pair for r in rows))
            for category in categories:
                def item(rows):
                    selected = [r for r in rows if r[field] == category]
                    if field == "verdict":
                        return len(selected)
                    return ratio(r["verdict"] == "pass" for r in selected)
                head.append(f"|{field} / {category}|" + "|".join(
                    transition([item(rows) for rows in pair]) for pair in data) + "|")
        if end:
            for sample, (before, after) in zip(samples, data):
                lost = sum(a["verdict"] == "pass" and b["verdict"] != "pass" for a, b in zip(before, after))
                gained = sum(a["verdict"] != "pass" and b["verdict"] == "pass" for a, b in zip(before, after))
                head.append(f"\n{sample} · новых полных успехов {gained}, утрачено {lost}.")
        head.append("")
    head.extend(["## API пяти ролей", "", "POST /api/v1/chat/ask через HTTP Kernel, web-сессия QA и auth:sanctum, транзакция с откатом. "
                 "Один запрос о ноябрьской выручке повторён со сменой роли без сброса кеша. Для ограниченной роли проверен собственный итог и отсутствие полного в тексте. Для client ожидается отказ.",
                 "", "|Запуск|Роль|HTTP|Проверка|", "|---|---|---|---|"])
    for run in [before_luna] + ([luna] if luna else []):
        api = load(run, "api")
        assert len({r["role"] for r in api}) == 5
        for row in api:
            head.append(f"|{run}|{row['role']}|{row['status']}|{'pass' if row['ok'] else 'fail'}|")
        head.append(f"|{run}|Вызовы драйвера API|—|{api[-1]['calls']}|")
    return "\n".join(head) + "\n"


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--before", default="start")
    parser.add_argument("--before-luna", default="luna-start")
    parser.add_argument("--after")
    parser.add_argument("--luna")
    parser.add_argument("--transitions", help="Additional development run using the separate transition set")
    args = parser.parse_args()
    if args.transitions:
        print(json.dumps(transition_summary(args.transitions), ensure_ascii=False, indent=2))
        raise SystemExit(0)
    print(render("Сопоставление замеров" if args.after else "Исходный замер", args.after, args.luna, args.before, args.before_luna))
