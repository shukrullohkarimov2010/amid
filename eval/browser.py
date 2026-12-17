"""Проверка реальных виджетов в Chrome. Запуск из корня, без HTTP."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

from playwright.sync_api import sync_playwright

fixture = r"""<?php
require 'vendor/autoload.php';
use App\DTO\ToolCall;
use App\Services\Charts\WidgetBuilder;
$build = static fn (array $data): array => (new WidgetBuilder)->build([
    new ToolCall('1', 'basket_analysis', [], ['success'=>true, 'data'=>$data]),
]);
$pivot = static fn (array $data, ?string $question = null): array => (new WidgetBuilder)->build([
    new ToolCall('2', 'run_pivot_query', [], ['success'=>true, 'data'=>$data]),
], $question);
$directory = (new WidgetBuilder)->build([new ToolCall('3', 'describe_data', [], ['success'=>true,'data'=>[
    'count'=>1137, 'label'=>'Товарные категории', 'dimension'=>'category', 'truncated'=>false,
    'values'=>array_map(static fn (int $i): string => 'Категория '.$i, range(1,1137)),
]])]);
echo json_encode([
    ...$directory,
    ...$build(['rows'=>[['receipt_count'=>0]], 'label'=>'Чай без молока']),
    ...$build(['rows'=>[['receipt_count'=>1234567]], 'label'=>'Кофе и молоко']),
    ...$build(['dimensions'=>['category'], 'rows'=>array_map(
        static fn (int $index): array => ['category'=>'Категория '.($index+1).' с длинным названием', 'receipt_count'=>50000-$index],
        range(0,49)
    )]),
    $pivot(['rows'=>[['revenue'=>25, 'share_of_whole_percent'=>2.45]], 'measures'=>['revenue'=>['label'=>'Выручка']]])[0],
    $pivot(['category'=>'Бакалея', 'stores_checked'=>3, 'rows'=>[['warehouse'=>'Магазин А', 'orders_count'=>0], ['warehouse'=>'Магазин Б', 'orders_count'=>0]]])[0],
    $pivot(['dimensions'=>['warehouse'], 'measures'=>['revenue'=>['label'=>'Оборот'], 'margin'=>['label'=>'Маржа']],
        'rows'=>[['warehouse'=>'Филиал А', 'revenue'=>1234.56, 'margin'=>null],
                 ['warehouse'=>'Филиал Б', 'revenue'=>0, 'margin'=>-25]]], 'Покажи таблицей')[0],
], JSON_THROW_ON_ERROR);
"""
specs = json.loads(subprocess.check_output(["php"], input=fixture.encode("utf8")))
assert len(specs) == 8
directory, specs = specs[:2], specs[2:]
primary, derived, table = specs[:3], specs[3:5], specs[5:]
assert table[0]['type'] == 'table'
assert derived[0]["unit"] == "%" and derived[0]["value"] == 2.45
assert [item["value"] for item in derived[1]["items"]] == [0, 0]
css = max(Path("public/build/assets").glob("app-*.css"), key=lambda path: path.stat().st_mtime)
esbuild = Path("node_modules/.bin") / ("esbuild.cmd" if os.name == "nt" else "esbuild")
with tempfile.TemporaryDirectory() as folder, sync_playwright() as playwright:
    script = Path(folder) / "widgets.js"
    subprocess.run([str(esbuild), "resources/js/ai-widgets.js", "--bundle",
                    "--global-name=QA", f"--outfile={script}"], check=True)
    browser = playwright.chromium.launch(channel="chrome", headless=True)
    for width in [320, 390, 768, 1366]:
        page = browser.new_page(viewport={"width": width, "height": 850})
        def products(route):
            args = route.request.post_data_json
            assert args["category"] == "Категория 1136" and args["source"] == "sales"
            offset = (args["page"] - 1) * 50
            rows = [{"name": f"Чай {i}", "article": "Д", "sku": f"{i:05}", "unit": "шт", "quantity": 0}
                    for i in range(offset + 1, min(52, offset + 51))]
            route.fulfill(json={"page": args["page"], "total": 51, "size": 50, "items": rows})

        page.route("**/*", lambda route: route.abort())
        page.route("**/chat/category-products", products)
        page.route("**/chat/table-page", lambda route: route.fulfill(json={
            "page": 4, "rows": [{"category": f"Группа {i}", "revenue": i} for i in range(90, 95)],
            "from": 91, "to": 95, "total": 95, "size": 30, "pages": 4,
        }))
        errors = []
        page.on("pageerror", lambda exc: errors.append(str(exc)))
        page.set_content('<html lang="ru"><head><base href="http://localhost/"></head><body><main class="chat-dashboard-body"></main></body></html>')
        page.add_style_tag(path=css)
        page.add_script_tag(path=script)
        page.evaluate("specs => document.querySelector('main').append(QA.createWidgetPanel(specs))", primary)
        values = page.locator(".ai-kpi-value").all_text_contents()
        assert ["".join(v.split()) for v in values] == ["0", "1234567"], values
        assert page.locator(".ai-kpi-caption").all_text_contents() == ["Чай без молока", "Кофе и молоко"]
        assert page.locator(".ai-top-name").all_text_contents() == [x["label"] for x in primary[-1]["items"]]
        displayed = page.locator(".ai-top-value").all_text_contents()
        assert ["".join(v.split()) for v in displayed] == [str(x["value"]) for x in primary[-1]["items"]]
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", derived)
        share = page.locator(".ai-kpi-value").inner_text()
        assert "".join(share.split()).replace(",", ".") == "2.45%", share
        assert page.locator(".ai-top-name").all_text_contents() == ["Магазин А", "Магазин Б"]
        assert page.locator(".ai-top-value").all_text_contents() == ["0", "0"]
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", table)
        headers = page.locator("thead th").all_text_contents()
        assert any("Оборот" in h for h in headers) and any("Маржа" in h for h in headers), headers
        records = [row.locator("td").all_text_contents() for row in page.locator("tbody tr").all()]
        assert len(records) == 2, records
        cells = [["".join(cell.split()).replace(",", ".").replace("−", "-") for cell in row] for row in records]
        assert cells[0][-3:] == ["ФилиалА", "1234.56", "—"], cells
        assert cells[1][-3:] == ["ФилиалБ", "0", "-25"], cells
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", directory)
        assert page.locator("tbody tr").count() == 50
        assert page.locator("tbody td").first.inner_text() == "Категория 1"
        page.get_by_label("Страница 23", exact=True).click()
        assert page.locator("tbody tr").count() == 37
        assert page.locator("tbody td").last.inner_text() == "Категория 1137"
        search = page.get_by_label("Поиск по всему списку")
        search.fill("1136 КАТЕГОРИЯ")
        assert page.locator("tbody td").all_text_contents() == ["Категория 1136"]
        page.locator("tbody tr").first.click()
        dialog = page.get_by_role("dialog")
        dialog.get_by_text("Чай 1", exact=True).wait_for(timeout=4000)
        dialog.get_by_label("Следующая страница").click()
        dialog.get_by_text("Чай 51", exact=True).wait_for(timeout=4000)
        assert dialog.locator("tbody td").all_text_contents() == ["Чай 51", "00051", "Д", "шт", "0"]
        page.keyboard.press("Escape")
        assert dialog.count() == 0
        search.fill("неизвестное")
        assert page.locator("tbody tr").count() == 0
        search.fill("")
        assert page.locator("tbody tr").count() == 50
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        charts = [{"type": "bar", "title": "Тест", "labels": [str(i) for i in range(68)],
                   "datasets": [{"label": "Ряд", "data": list(range(68))}]}]
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", charts)
        page.get_by_label("Страница 3", exact=True).click(timeout=3000)
        assert page.locator(".ai-widget-chart").evaluate("box => box.chart.data.datasets[0].data") == list(range(60, 68))
        charts[0].update({"label_field": "category", "chart_pages": {"token": "test", "size": 30, "total": 95}})
        charts[0]["datasets"][0]["label"] = "revenue"
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", charts)
        page.get_by_label("Страница 4", exact=True).click(timeout=3000)
        page.wait_for_function("() => document.querySelector('.ai-widget-chart').chart.data.labels[0] === 'Группа 90'", timeout=4000)
        assert page.locator(".ai-widget-chart").evaluate("box => box.chart.data.datasets[0].data") == list(range(90, 95))
        long_list = [{"type": "top-list", "title": "Тест", "items": [{"label": str(i), "value": i} for i in range(55)]}]
        page.evaluate("specs => document.querySelector('main').replaceChildren(QA.createWidgetPanel(specs))", long_list)
        page.get_by_label("Страница 2", exact=True).click()
        assert page.locator(".ai-top-row:visible .ai-top-name").all_text_contents() == [str(i) for i in range(50, 55)]
        def circle_offered(count, limit):
            spec = {"type": "bar", "title": "T", "labels": [f"К{i}" for i in range(count)], "label_field": "category",
                    "label_is_time": False, "datasets": [{"label": "revenue", "title": "Выручка", "data": [10 - i for i in range(count)]}]}
            if limit is not None:
                spec["max_slices"] = limit
            page.evaluate("s => document.querySelector('main').replaceChildren(QA.createWidgetPanel(s))", [spec])
            return "Круговая" in page.locator("main").inner_html()

        # Предел долей круга задаёт сервер (spec.max_slices); без него клиент круг не предлагает.
        assert circle_offered(5, 6) and not circle_offered(8, 6) and not circle_offered(5, None)
        total = [{"type": "kpi", "title": "Себестоимость", "caption": "Итог по всей выборке", "value": 82012632.41, "unit": ""}]
        page.evaluate("s => document.querySelector('main').replaceChildren(QA.createWidgetPanel(s))", total)
        assert page.locator(".ai-kpi-value").all_text_contents() == ["82\xa0012\xa0632,41"], page.locator(".ai-kpi-value").all_text_contents()
        assert page.locator(".ai-kpi-caption").all_text_contents() == ["Итог по всей выборке"]
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth"), width
        assert not errors, errors
        print(width, "OK")
        page.close()
    browser.close()
