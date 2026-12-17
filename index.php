<?php
declare(strict_types=1);

$dataDir = __DIR__ . '/data';
$dataFile = $dataDir . '/materiales.json';
$categoryFile = $dataDir . '/categorias.json';
$recipeFile = $dataDir . '/tablas_costos.json';
if (!is_dir($dataDir)) mkdir($dataDir, 0775, true);
if (!file_exists($dataFile)) file_put_contents($dataFile, "[]\n", LOCK_EX);
if (!file_exists($categoryFile)) file_put_contents($categoryFile, "[]\n", LOCK_EX);
if (!file_exists($recipeFile)) file_put_contents($recipeFile, "[]\n", LOCK_EX);

function materials(string $file): array {
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
}
function text(mixed $value): string { return trim((string) $value); }
function esc(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function saveMaterials(string $file, array $data): void {
    file_put_contents($file, json_encode(array_values($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL, LOCK_EX);
}
function skuPrefix(string $category): string {
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $category);
    $letters = preg_replace('/[^A-Z0-9]/i', '', strtoupper($ascii ?: $category));
    return substr($letters ?: 'MAT', 0, 3);
}
function nextSku(array $items, string $category): string {
    $prefix = skuPrefix($category);
    $highest = 0;
    foreach ($items as $item) {
        if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/i', (string) ($item['sku'] ?? ''), $match)) {
            $highest = max($highest, (int) $match[1]);
        }
    }
    return $prefix . '-' . str_pad((string) ($highest + 1), 4, '0', STR_PAD_LEFT);
}

$items = materials($dataFile);
$recipes = materials($recipeFile);
if (($_GET['ajax'] ?? '') === 'materials') {
    $search = strtolower(text($_GET['q'] ?? ''));
    $result = [];
    foreach ($items as $item) {
        $haystack = strtolower(implode(' ', [$item['sku'] ?? '', $item['name'] ?? '', $item['category'] ?? '']));
        if ($search !== '' && !str_contains($haystack, $search)) continue;
        $quantity = (float) ($item['quantity'] ?? 0);
        $result[] = ['id' => $item['id'] ?? '', 'sku' => $item['sku'] ?? '', 'name' => $item['name'] ?? '', 'category' => $item['category'] ?? '', 'unit' => $item['unit'] ?? '', 'cost' => $quantity > 0 ? (float) ($item['producerCost'] ?? 0) / $quantity : 0];
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}
$categories = array_values(array_unique(array_filter(array_map('text', materials($categoryFile)))));
foreach ($items as $item) {
    $legacyCategory = text($item['category'] ?? '');
    if ($legacyCategory !== '' && !in_array($legacyCategory, $categories, true)) $categories[] = $legacyCategory;
}
sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
$categoryFileWasUpdated = materials($categoryFile) !== $categories;
if ($categoryFileWasUpdated) saveMaterials($categoryFile, $categories);
$notice = '';
$noticeClass = 'ok';
$units = ['kg' => 'Kilogramos (kg)', 'g' => 'Gramos (g)', 'L' => 'Litros (L)', 'ml' => 'Mililitros (ml)', 'pieza' => 'Piezas'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = text($_POST['action'] ?? '');
    $sku = text($_POST['sku'] ?? '');
    if ($action === 'save_recipe') {
        $recipeId = text($_POST['recipe_id'] ?? '');
        $recipeType = text($_POST['recipe_type'] ?? 'receta');
        if (!in_array($recipeType, ['receta', 'platillo'], true)) $recipeType = 'receta';
        $recipe = ['id' => $recipeId !== '' ? $recipeId : bin2hex(random_bytes(6)), 'type' => $recipeType, 'name' => text($_POST['recipe_name'] ?? ''), 'description' => text($_POST['recipe_description'] ?? ''), 'outputQty' => (float) ($_POST['output_qty'] ?? 0), 'outputUnit' => text($_POST['output_unit'] ?? 'pieza'), 'productionQty' => (float) ($_POST['production_qty'] ?? 1), 'errorPct' => (float) ($_POST['error_pct'] ?? 0), 'salePrice' => (float) ($_POST['sale_price'] ?? 0), 'operatingPct' => (float) ($_POST['operating_pct'] ?? 0), 'instructions' => text($_POST['instructions'] ?? ''), 'lines' => []];
        $lineMaterials = $_POST['line_material'] ?? [];
        $lineStandard = $_POST['line_standard'] ?? [];
        $lineProduction = $_POST['line_production'] ?? [];
        $lineUnits = $_POST['line_unit'] ?? [];
        foreach ((array) $lineMaterials as $index => $materialId) {
            foreach ($items as $item) if (($item['id'] ?? '') === text($materialId)) {
                $standard = max(0, (float) ($lineStandard[$index] ?? 0));
                $production = max(0, (float) ($lineProduction[$index] ?? $standard));
                $selectedUnit = text($lineUnits[$index] ?? $item['unit']);
                if (!array_key_exists($selectedUnit, $units)) $selectedUnit = $item['unit'];
                $recipe['lines'][] = ['materialId' => $item['id'], 'sku' => $item['sku'], 'name' => $item['name'], 'standardQty' => $standard, 'productionQty' => $production, 'unit' => $selectedUnit];
                break;
            }
        }
        if ($recipe['name'] === '' || $recipe['productionQty'] <= 0) { $notice = 'Captura el nombre del producto y una cantidad a producir mayor que cero.'; $noticeClass = 'error'; }
            else { $found = false; foreach ($recipes as $i => $oldRecipe) if (($oldRecipe['id'] ?? '') === $recipe['id']) { $recipes[$i] = $recipe; $found = true; break; } if (!$found) $recipes[] = $recipe; saveMaterials($recipeFile, $recipes); header('Location: index.php?recipe_saved=1&recipe=' . rawurlencode($recipe['id']) . '#costos'); exit; }
    } elseif ($action === 'save_category') {
        $newCategory = text($_POST['new_category'] ?? '');
        if ($newCategory === '') {
            $notice = 'Escribe el nombre de la categoría.';
            $noticeClass = 'error';
        } elseif (in_array($newCategory, $categories, true)) {
            $notice = 'Esa categoría ya existe.';
            $noticeClass = 'error';
        } else {
            $categories[] = $newCategory;
            sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
            saveMaterials($categoryFile, $categories);
            header('Location: index.php?category_saved=1'); exit;
        }
    } elseif ($action === 'save') {
        $category = text($_POST['category'] ?? '');
        $name = text($_POST['name'] ?? '');
        $entryDate = text($_POST['entry_date'] ?? '');
        $producerCost = filter_var($_POST['producer_cost'] ?? null, FILTER_VALIDATE_FLOAT);
        $quantity = filter_var($_POST['entry_quantity'] ?? null, FILTER_VALIDATE_FLOAT);
        $unit = text($_POST['unit'] ?? '');
        $id = text($_POST['id'] ?? '');
        if ($id === '') $sku = nextSku($items, $category);
        if ($category === '' || $name === '' || $entryDate === '' || $producerCost === false || $quantity === false || $unit === '') {
            $notice = 'Completa categoría y todos los campos obligatorios del registro.';
            $noticeClass = 'error';
        } else {
            $old = [];
            foreach ($items as $item) if (($item['id'] ?? '') === $id) { $old = $item; break; }
            $record = compact('sku', 'category', 'name', 'entryDate', 'producerCost', 'quantity', 'unit');
            $record['stocks'] = $old['stocks'] ?? [];
            $record['producerCost'] = (float) $record['producerCost'];
            $record['quantity'] = (float) $record['quantity'];
            $record['id'] = $id !== '' ? $id : bin2hex(random_bytes(6));
            if (!in_array($category, $categories, true)) {
                $categories[] = $category;
                sort($categories, SORT_NATURAL | SORT_FLAG_CASE);
                saveMaterials($categoryFile, $categories);
            }
            $found = false;
            foreach ($items as $i => $item) {
                if (($item['id'] ?? '') === $record['id']) { $items[$i] = $record; $found = true; break; }
            }
            if (!$found) $items[] = $record;
            saveMaterials($dataFile, $items);
            header('Location: index.php?saved=1'); exit;
        }
    } elseif ($action === 'save_stock') {
        $stockId = text($_POST['stock_id'] ?? '');
        $productId = text($_POST['product_id'] ?? '');
        $stockQuantity = filter_var($_POST['stock_quantity'] ?? null, FILTER_VALIDATE_FLOAT);
        $productionDate = text($_POST['production_date'] ?? '');
        $lot = text($_POST['lot_number'] ?? '');
        $productionCost = filter_var($_POST['production_unit_cost'] ?? null, FILTER_VALIDATE_FLOAT);
        $productIndex = null;
        foreach ($items as $i => $item) if (($item['id'] ?? '') === $productId) { $productIndex = $i; break; }
        if ($productIndex === null || $stockQuantity === false || $stockQuantity < 0 || $productionDate === '' || $lot === '' || $productionCost === false || $productionCost < 0) {
            $notice = 'Completa producto, cantidad, fecha de producción, lote y costo unitario.';
            $noticeClass = 'error';
        } else {
            $stock = ['id' => $stockId !== '' ? $stockId : bin2hex(random_bytes(6)), 'quantity' => (float) $stockQuantity, 'productionDate' => $productionDate, 'lot' => $lot, 'productionCost' => (float) $productionCost];
            $items[$productIndex]['stocks'] = array_values($items[$productIndex]['stocks'] ?? []);
            $found = false;
            foreach ($items[$productIndex]['stocks'] as $j => $entry) if (($entry['id'] ?? '') === $stock['id']) { $items[$productIndex]['stocks'][$j] = $stock; $found = true; break; }
            if (!$found) $items[$productIndex]['stocks'][] = $stock;
            saveMaterials($dataFile, $items);
            header('Location: index.php#stock'); exit;
        }
    } elseif ($action === 'delete') {
        $items = array_values(array_filter($items, fn (array $item): bool => ($item['id'] ?? '') !== text($_POST['id'] ?? '')));
        saveMaterials($dataFile, $items);
        header('Location: index.php?deleted=1'); exit;
    }
}
if (isset($_GET['saved'])) $notice = 'Registro guardado correctamente.';
if (isset($_GET['deleted'])) $notice = 'Registro eliminado correctamente.';
if (isset($_GET['category_saved'])) $notice = 'Categoría creada correctamente.';
if (isset($_GET['recipe_saved'])) $notice = 'Tabla de receta guardada correctamente.';
$query = strtolower(text($_GET['q'] ?? ''));
$visible = array_values(array_filter($items, function (array $item) use ($query): bool {
    return $query === '' || str_contains(strtolower(implode(' ', [$item['sku'] ?? '', $item['category'] ?? '', $item['name'] ?? ''])), $query);
}));
usort($visible, fn (array $a, array $b): int => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
$warehouseInvestment = array_sum(array_map(fn (array $item): float => (float) ($item['producerCost'] ?? 0), $items));
$units = ['kg' => 'Kilogramos (kg)', 'g' => 'Gramos (g)', 'L' => 'Litros (L)', 'ml' => 'Mililitros (ml)', 'pieza' => 'Piezas'];
$stockRows = [];
foreach ($items as $item) foreach (($item['stocks'] ?? []) as $stock) $stockRows[] = ['product' => $item, 'stock' => $stock];
$stockQuery = strtolower(text($_GET['stock_q'] ?? ''));
$visibleStock = array_values(array_filter($stockRows, fn (array $row): bool => $stockQuery === '' || str_contains(strtolower(implode(' ', [$row['product']['sku'] ?? '', $row['product']['name'] ?? '', $row['stock']['lot'] ?? ''])), $stockQuery)));
$recipeId = text($_GET['recipe'] ?? '');
$currentRecipe = null;
foreach ($recipes as $recipe) if (($recipe['id'] ?? '') === $recipeId) { $currentRecipe = $recipe; break; }
if ($currentRecipe === null && $recipes) $currentRecipe = $recipes[0];
if ($currentRecipe === null) $currentRecipe = ['id' => '', 'type' => 'receta', 'name' => '', 'description' => '', 'outputQty' => 0, 'outputUnit' => 'pieza', 'productionQty' => 1, 'errorPct' => 0, 'salePrice' => 0, 'operatingPct' => 0, 'instructions' => '', 'lines' => []];
$editingRecipe = isset($_GET['edit']) || isset($_GET['new_recipe']);
function realUnitCost(array $item): float { $quantity = (float) ($item['quantity'] ?? 0); return $quantity > 0 ? (float) ($item['producerCost'] ?? 0) / $quantity : 0; }
$recipeMaterialTotal = 0;
foreach (($currentRecipe['lines'] ?? []) as $line) { foreach ($items as $item) if (($item['id'] ?? '') === ($line['materialId'] ?? '')) { $recipeMaterialTotal += (float) ($line['productionQty'] ?? 0) * realUnitCost($item); break; } }
$recipeOperating = $recipeMaterialTotal * ((float) ($currentRecipe['operatingPct'] ?? 0) / 100);
$recipeProductionTotal = $recipeMaterialTotal + $recipeOperating;
$recipeUnitCost = ((float) ($currentRecipe['productionQty'] ?? 0)) > 0 ? $recipeProductionTotal / (float) $currentRecipe['productionQty'] : 0;
$recipeUtility = (float) ($currentRecipe['salePrice'] ?? 0) - $recipeProductionTotal;
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Almacén | Lote 1</title>
<style>
.layout{display:flex;min-height:calc(100vh - 82px)}.sidebar{width:235px;flex:0 0 235px;padding:28px 16px;background:#fff;border-right:1px solid #e4e9f2}.sidebar-title{padding:0 14px 15px;color:#667085;font-size:11px;font-weight:800;letter-spacing:.08em;text-transform:uppercase}.side-link{display:flex;align-items:center;gap:10px;margin:4px 0;padding:12px 14px;border-radius:8px;color:#475467;text-decoration:none;font-weight:600}.side-link:hover{background:#f1f4fb;color:#3159c7}.side-link.active{background:#eaf0ff;color:#3159c7}.side-icon{width:20px;text-align:center}.content{width:min(1400px,94%);margin:34px auto 60px;flex:1}.stock-section{display:none}.stock-section:target{display:block}.stock-section:target~#almacen{display:none}
:root{font-family:Inter,Arial,sans-serif;color:#1d2939;background:#f5f7fb}*{box-sizing:border-box}body{margin:0}header{padding:20px 5%;background:#172b4d;color:white;display:flex;justify-content:space-between;align-items:center}header h1{margin:0;font-size:20px}header small{color:#b8c7e4}.back{color:#dce6ff;text-decoration:none}main{width:min(1400px,94%);margin:34px auto 60px}.heading{display:flex;justify-content:space-between;align-items:end;gap:20px;margin-bottom:24px}.heading h2{margin:0 0 5px;font-size:32px}.heading p{margin:0;color:#667085}.primary,.secondary,.action{border:0;border-radius:8px;padding:10px 14px;font:inherit;font-weight:700;cursor:pointer}.primary{background:#4f7cff;color:white}.secondary{background:white;border:1px solid #d7deeb;color:#344054}.cards{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px}.card,.panel{background:white;border:1px solid #e4e9f2;border-radius:13px}.card{padding:17px 20px}.card span{color:#667085;font-size:13px}.card strong{display:block;margin-top:5px;font-size:26px}.panel{overflow:hidden}.toolbar{padding:16px 20px;border-bottom:1px solid #edf0f5;display:flex;justify-content:space-between;gap:15px;align-items:center}.toolbar h3{margin:0}.search{display:flex;gap:8px}.search input,.field input,.field select{border:1px solid #d7deeb;border-radius:7px;padding:9px;font:inherit}.search input{width:250px}table{border-collapse:collapse;width:100%;min-width:1100px}th,td{padding:13px 16px;border-bottom:1px solid #edf0f5;text-align:left;font-size:13px}th{background:#fbfcfe;color:#667085;text-transform:uppercase;font-size:11px;letter-spacing:.04em}.name{font-weight:700}.muted{color:#667085;font-size:12px}.actions{display:flex;gap:6px}.action{padding:7px 9px;background:white;border:1px solid #d7deeb;font-size:12px}.delete{color:#b42318}.empty{text-align:center;padding:50px;color:#667085}.notice{padding:12px 15px;margin-bottom:18px;border-radius:8px;background:#e9f8ef;color:#176b3b}.notice.error{background:#fff0f0;color:#b42318}dialog{width:min(94%,650px);padding:0;border:0;border-radius:14px;box-shadow:0 20px 60px #10182840}dialog::backdrop{background:#0f172a7a}.modal-head{padding:18px 22px;border-bottom:1px solid #edf0f5;display:flex;justify-content:space-between}.modal-head h3{margin:0}.close{border:0;background:none;font-size:22px;color:#667085;cursor:pointer}.form{padding:22px;display:grid;grid-template-columns:repeat(2,1fr);gap:14px}.field{display:grid;gap:5px}.field label{font-size:12px;font-weight:700}.full{grid-column:1/-1}.modal-actions{grid-column:1/-1;display:flex;justify-content:flex-end;gap:8px;margin-top:5px}@media(max-width:700px){.heading,.toolbar,header{align-items:flex-start;flex-direction:column}.cards{grid-template-columns:1fr 1fr}.search,.search input{width:100%}.form{grid-template-columns:1fr}.full{grid-column:auto}.modal-actions{grid-column:auto}}
</style><style>.heading-actions{display:flex;align-items:center;gap:14px}.investment{padding:10px 16px;border:1px solid #d8e2f2;border-radius:10px;background:#fff;box-shadow:0 4px 12px #172b4d12}.investment span{display:block;color:#667085;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}.investment strong{display:block;margin-top:3px;color:#172b4d;font-size:22px}.category-control{display:flex;gap:8px}.category-control select{flex:1}.category-control button{white-space:nowrap;padding:8px 10px}@media(max-width:700px){.heading-actions{width:100%;justify-content:space-between;flex-wrap:wrap}}</style></head>
<style>.top-tools{display:flex;align-items:center;gap:7px;margin-left:auto}.top-tool{border:1px solid #9fb5d7;border-radius:9px;padding:9px 13px;color:#eef4ff;background:#233e68;text-decoration:none;font-size:13px;font-weight:700;white-space:nowrap}.top-tool:hover,.top-tool.active{background:#3159c7;border-color:#75a0f2}.top-tool.active{box-shadow:0 0 0 2px #5f8df055}@media(max-width:1100px){header{flex-wrap:wrap}.top-tools{order:3;width:100%;margin-left:0;overflow:auto}}</style></head>
<style>.cost-section{display:none}.cost-section:target{display:block}.cost-section:target~#stock,.cost-section:target~#almacen{display:none}.section-kicker{margin:0 0 5px;color:#4f7cff;text-transform:uppercase;font-size:11px;font-weight:800;letter-spacing:.08em}.recipe-selector{display:flex;align-items:end;gap:10px}.recipe-selector label{display:grid;gap:5px;font-size:12px;font-weight:700}.recipe-selector select{min-width:220px;border:1px solid #d7deeb;border-radius:8px;padding:10px;font:inherit}.recipe-header{display:grid;grid-template-columns:1.5fr 1fr;gap:18px;padding:20px;margin-bottom:18px}.recipe-fields,.recipe-numbers{display:grid;gap:12px}.recipe-numbers{grid-template-columns:repeat(3,1fr)}.recipe-header label,.instructions{display:grid;gap:6px;font-size:12px;font-weight:700}.recipe-header input,.recipe-header textarea,.instructions textarea{width:100%;border:1px solid #d7deeb;border-radius:8px;padding:10px;font:inherit;resize:vertical}.cost-list{overflow:hidden}.cost-table-wrap{overflow:auto}.cost-table{min-width:1080px}.cost-table input{width:100%;border:1px solid #d7deeb;border-radius:6px;padding:7px;font:inherit}.cost-table th{white-space:normal}.cost-table tfoot th{background:#f5f8ff;color:#172b4d}.new-line td{background:#fbfcff}.add-row{border:0;background:none;color:#3159c7;font-weight:800;cursor:pointer}.remove-line{border:0;background:#fff0f0;color:#b42318;border-radius:6px;font-size:18px;cursor:pointer}.production-bottom{display:grid;grid-template-columns:1.4fr 1fr;gap:18px;margin-top:18px}.instructions{padding:18px}.summary{padding:18px}.summary h3{margin:0 0 12px}.summary div{display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #edf0f5;font-size:13px}.summary-total{font-size:15px!important;color:#172b4d}.save-costs{display:flex;justify-content:flex-end;margin-top:18px}.picker-body{padding:18px}.picker-body>input{width:100%;border:1px solid #d7deeb;border-radius:8px;padding:11px;font:inherit;margin-bottom:12px}.material-option{width:100%;display:grid;grid-template-columns:100px 1fr auto;gap:12px;text-align:left;border:0;border-bottom:1px solid #edf0f5;background:#fff;padding:12px;cursor:pointer}.material-option:hover{background:#f1f5ff}.material-option small{color:#667085}.material-option[hidden]{display:none}@media(max-width:800px){.recipe-header,.production-bottom{grid-template-columns:1fr}.recipe-numbers{grid-template-columns:1fr}.recipe-selector{align-items:stretch;flex-direction:column}}
</style><body>
<header><div><h1>Lote 1</h1><small>Administración de producción</small></div><nav class="top-tools" aria-label="Herramientas principales"><a class="top-tool" href="/">▱ Proyecto⌄</a><a class="top-tool" href="/">⚒ Lista⌄</a><a class="top-tool" href="/">▦ Catálogos⌄</a><a class="top-tool active" href="#costos">▤ Tabla de costos</a></nav><a class="back" href="/">← Mis proyectos</a></header>
<div class="layout"><aside class="sidebar"><div class="sidebar-title">Catálogo</div><a class="side-link" href="#stock"><span class="side-icon">▣</span>Stock</a><a class="side-link" href="#almacen"><span class="side-icon">▤</span>Almacén</a><a class="side-link active" href="#costos"><span class="side-icon">▥</span>Tabla de costos</a></aside><main class="content cost-section" id="costos">
<section class="panel recipe-catalog"><div class="toolbar"><div><h3>Recetas guardadas</h3><span class="muted">Selecciona una receta para editarla o crea una nueva.</span></div><button class="primary" type="button" id="newRecipeTop">+ Nueva receta</button></div><?php if (!$recipes): ?><div class="empty">Todavía no hay recetas guardadas.</div><?php else: ?><div style="overflow:auto"><table><thead><tr><th>Receta</th><th>Descripción</th><th>Cantidad a producir</th><th>Costo total</th><th>Acción</th></tr></thead><tbody><?php foreach ($recipes as $recipe): $recipeTotal = 0; foreach (($recipe['lines'] ?? []) as $recipeLine) foreach ($items as $recipeItem) if (($recipeItem['id'] ?? '') === ($recipeLine['materialId'] ?? '')) { $recipeTotal += (float)($recipeLine['productionQty'] ?? 0) * realUnitCost($recipeItem); break; } ?><tr><td class="name"><?= esc($recipe['name'] ?? '') ?></td><td><?= esc($recipe['description'] ?? '') ?></td><td><?= number_format((float)($recipe['productionQty'] ?? 0), 3) ?></td><td>$<?= number_format($recipeTotal, 2) ?></td><td><a class="action" href="?recipe=<?= esc($recipe['id']) ?>#costos">Editar</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="heading"><div><p class="section-kicker">Lista de materiales</p><h2>Tabla de costos</h2><p>Construye la receta de cada producto y conoce su costo de producción.</p></div><div class="recipe-selector"><label>Producto<select onchange="location.href='#costos&recipe='+this.value"><option value="">Seleccionar producto</option><?php foreach ($recipes as $recipe): ?><option value="<?= esc($recipe['id']) ?>" <?= ($recipe['id'] ?? '') === ($currentRecipe['id'] ?? '') ? 'selected' : '' ?>><?= esc($recipe['name']) ?></option><?php endforeach; ?></select></label><button class="primary" type="button" id="newRecipe">+ Nuevo producto</button></div></section>
<form method="post" class="cost-editor"><input type="hidden" name="action" value="save_recipe"><input type="hidden" name="recipe_id" value="<?= esc($currentRecipe['id']) ?>"><section class="recipe-header panel"><div class="recipe-fields"><label>Nombre del producto<input name="recipe_name" value="<?= esc($currentRecipe['name']) ?>" required placeholder="Ej. Plato, botella o paquete"></label><label>Descripción<textarea name="recipe_description" rows="2" placeholder="Descripción del producto"><?= esc($currentRecipe['description']) ?></textarea></label></div><div class="recipe-numbers"><label>Cantidad a producir<input name="production_qty" type="number" min="0.001" step="0.001" value="<?= esc($currentRecipe['productionQty']) ?>"></label><label>Precio de venta<input name="sale_price" type="number" min="0" step="0.01" value="<?= esc($currentRecipe['salePrice']) ?>"></label><label>Gasto operativo %<input name="operating_pct" type="number" min="0" step="0.01" value="<?= esc($currentRecipe['operatingPct']) ?>"></label></div></section>
<section class="panel cost-list"><div class="toolbar"><div><h3>Insumos del producto</h3><span class="muted">El último renglón permite agregar un nuevo material.</span></div><button class="secondary" type="button" id="openMaterialPicker">+ Agregar insumo</button></div><div class="cost-table-wrap"><table class="cost-table"><thead><tr><th>SKU</th><th>Insumo</th><th>Cantidad estándar</th><th>Unidad de medida</th><th>Costo real</th><th>Cantidad de producción</th><th>Costo de producción</th><th></th></tr></thead><tbody id="recipeLines"><?php foreach (($currentRecipe['lines'] ?? []) as $index => $line): $lineItem = null; foreach ($items as $item) if (($item['id'] ?? '') === ($line['materialId'] ?? '')) { $lineItem = $item; break; } if (!$lineItem) continue; ?><tr data-line><td><input type="hidden" name="line_material[]" value="<?= esc($lineItem['id']) ?>"><strong><?= esc($lineItem['sku']) ?></strong></td><td class="name"><?= esc($lineItem['name']) ?></td><td><input class="line-standard" name="line_standard[]" type="number" min="0" step="0.001" value="<?= esc($line['standardQty'] ?? 0) ?>"></td><td><?= esc($units[$lineItem['unit']] ?? $lineItem['unit']) ?></td><td>$<?= number_format(realUnitCost($lineItem), 4) ?></td><td><input class="line-production" name="line_production[]" type="number" min="0" step="0.001" value="<?= esc($line['productionQty'] ?? 0) ?>"></td><td class="line-total">$<?= number_format((float)($line['productionQty'] ?? 0) * realUnitCost($lineItem), 2) ?></td><td><button class="remove-line" type="button">×</button></td></tr><?php endforeach; ?><tr class="new-line"><td colspan="2"><button type="button" class="add-row" id="openMaterialPickerRow">＋ Agregar nuevo insumo</button></td><td colspan="6" class="muted">Busca y selecciona un material del almacén</td></tr></tbody><tfoot><tr><th colspan="6">Costo total de insumos</th><th colspan="2" id="materialsTotal">$<?= number_format($recipeMaterialTotal, 2) ?></th></tr></tfoot></table></div></section>
<section class="production-bottom"><label class="instructions panel">Instrucciones de producción<textarea name="instructions" rows="6" placeholder="1. Preparar...&#10;2. Mezclar...&#10;3. Empacar..."><?= esc($currentRecipe['instructions']) ?></textarea></label><div class="summary panel"><h3>Resumen de costos</h3><div><span>Costo total de insumos</span><strong id="summaryMaterials">$<?= number_format($recipeMaterialTotal, 2) ?></strong></div><div><span>Gastos operativos</span><strong id="summaryOperating">$<?= number_format($recipeOperating, 2) ?></strong></div><div class="summary-total"><span>Costo total de producción</span><strong id="summaryProduction">$<?= number_format($recipeProductionTotal, 2) ?></strong></div><div><span>Costo unitario</span><strong id="summaryUnit">$<?= number_format($recipeUnitCost, 2) ?></strong></div><div><span>Utilidad bruta</span><strong id="summaryUtility">$<?= number_format($recipeUtility, 2) ?></strong></div></div></section><div class="save-costs"><button class="primary" type="submit">Guardar tabla de costos</button></div></form></main>
<main class="content stock-section" id="stock">
<?php if ($notice !== '' && isset($_GET['stock'])): ?><div class="notice <?= esc($noticeClass) ?>"><?= esc($notice) ?></div><?php endif; ?>
<section class="heading"><div><h2>Stock</h2><p>Lotes y costos unitarios por producto.</p></div><button class="primary" type="button" id="newStock">+ Nuevo registro</button></section>
<section class="cards"><div class="card"><span>Registros de stock</span><strong><?= count($stockRows) ?></strong></div><div class="card"><span>Unidades disponibles</span><strong><?= number_format(array_sum(array_map(fn($x)=>(float)($x['stock']['quantity']??0),$stockRows)),2) ?></strong></div><div class="card"><span>Lotes registrados</span><strong><?= count($stockRows) ?></strong></div></section>
<section class="panel"><div class="toolbar"><h3>Existencias por lote</h3><form class="search" method="get"><input type="hidden" name="stock" value="1"><input name="stock_q" value="<?= esc($_GET['stock_q'] ?? '') ?>" placeholder="Buscar por SKU, producto o lote"><button class="secondary">Buscar</button></form></div>
<?php if (!$visibleStock): ?><div class="empty">No hay registros de stock. Agrega el primero con “Nuevo registro”.</div><?php else: ?><div style="overflow:auto"><table><thead><tr><th>SKU</th><th>Producto</th><th>Cantidad</th><th>Unidad</th><th>Fecha producción</th><th>N.º lote</th><th>Costo unitario</th><th>Acciones</th></tr></thead><tbody>
<?php foreach ($visibleStock as $row): $item=$row['product']; $stock=$row['stock']; ?><tr><td><strong><?= esc($item['sku']) ?></strong></td><td class="name"><?= esc($item['name']) ?></td><td><?= esc($stock['quantity']) ?></td><td><?= esc($units[$item['unit']] ?? $item['unit']) ?></td><td><?= esc($stock['productionDate']) ?></td><td><?= esc($stock['lot']) ?></td><td>$<?= number_format((float)$stock['productionCost'],2) ?></td><td><button class="action edit-stock" type="button" data-item='<?= esc(json_encode(['productId'=>$item['id'],'stockId'=>$stock['id'],'quantity'=>$stock['quantity'],'productionDate'=>$stock['productionDate'],'lot'=>$stock['lot'],'productionCost'=>$stock['productionCost']], JSON_UNESCAPED_UNICODE)) ?>'>Editar</button></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
</main><main class="content" id="almacen">
<?php if ($notice !== ''): ?><div class="notice <?= esc($noticeClass) ?>"><?= esc($notice) ?></div><?php endif; ?>
<section class="heading"><div><h2>Almacén</h2><p>Catálogo e inventario controlado por SKU.</p></div><div class="heading-actions"><div class="investment"><span>Inversión en almacén</span><strong>$<?= number_format($warehouseInvestment, 2) ?></strong></div><button class="primary" type="button" id="new">+ Nuevo registro</button></div></section>
<section class="cards"><div class="card"><span>Productos registrados</span><strong><?= count($items) ?></strong></div><div class="card"><span>Unidades de ingreso</span><strong><?= number_format(array_sum(array_map(fn($x)=>(float)($x['quantity']??0),$items)),2) ?></strong></div><div class="card"><span>Productos activos</span><strong><?= count($items) ?></strong></div></section>
<section class="panel"><div class="toolbar"><h3>Lista principal de materiales</h3><form class="search" method="get"><input name="q" value="<?= esc($_GET['q'] ?? '') ?>" placeholder="Buscar por SKU, categoría o producto"><button class="secondary">Buscar</button></form></div>
<?php if (!$visible): ?><div class="empty">No hay registros. Agrega el primer producto con “Nuevo registro”.</div><?php else: ?><div style="overflow:auto"><table><thead><tr><th>SKU</th><th>Categoría</th><th>Nombre del producto</th><th>Fecha ingreso</th><th>Costo productor</th><th>Cantidad ingreso</th><th>Unidad</th><th>Acciones</th></tr></thead><tbody>
<?php foreach ($visible as $item): ?><tr><td><strong><?= esc($item['sku']) ?></strong></td><td><?= esc($item['category'] ?? 'Sin categoría') ?></td><td class="name"><?= esc($item['name']) ?></td><td><?= esc($item['entryDate']) ?></td><td>$<?= number_format((float)$item['producerCost'],2) ?></td><td><?= esc($item['quantity']) ?></td><td><?= esc($units[$item['unit']] ?? $item['unit']) ?></td><td><div class="actions"><button class="action edit" type="button" data-item='<?= esc(json_encode($item, JSON_UNESCAPED_UNICODE)) ?>'>Editar</button><form method="post" onsubmit="return confirm('¿Eliminar este registro?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= esc($item['id']) ?>"><button class="action delete">Eliminar</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
</main></div>
<dialog id="modal"><div class="modal-head"><h3 id="title">Nuevo registro de almacén</h3><button class="close" type="button" data-close>×</button></div><form class="form" method="post"><input type="hidden" name="action" value="save"><input type="hidden" name="id" id="id">
<div class="field"><label>Categoría *</label><input name="category" id="category" required placeholder="Ej. Materia prima"><small class="muted">El prefijo del SKU se toma de esta categoría.</small></div><div class="field"><label>SKU automático</label><input name="sku" id="sku" readonly placeholder="Se genera al guardar"><small class="muted">Ejemplo: MAT-0001</small></div><div class="field full"><label>Nombre del producto *</label><input name="name" id="name" required></div>
<div class="field"><label>Fecha de ingreso *</label><input type="date" name="entry_date" id="entryDate" required></div><div class="field"><label>Costo del productor *</label><input type="number" min="0" step="0.01" name="producer_cost" id="producerCost" required></div>
<div class="field"><label>Cantidad de ingreso *</label><input type="number" min="0" step="0.001" name="entry_quantity" id="quantity" required></div><div class="field"><label>Unidad de medida *</label><select name="unit" id="unit" required><?php foreach($units as $value=>$label): ?><option value="<?= esc($value) ?>"><?= esc($label) ?></option><?php endforeach; ?></select></div>
<div class="modal-actions"><button class="secondary" type="button" data-close>Cancelar</button><button class="primary">Guardar registro</button></div></form></dialog>
<dialog id="stockModal"><div class="modal-head"><h3>Nuevo registro de stock</h3><button class="close" type="button" data-close-stock>×</button></div><form class="form" method="post"><input type="hidden" name="action" value="save_stock"><input type="hidden" name="stock_id" id="stockId">
<div class="field full"><label>Producto *</label><select name="product_id" id="stockProduct" required><option value="">Selecciona un producto</option><?php foreach ($items as $item): ?><option value="<?= esc($item['id']) ?>"><?= esc($item['sku'].' · '.$item['name']) ?></option><?php endforeach; ?></select></div>
<div class="field"><label>Cantidad disponible *</label><input type="number" min="0" step="0.001" name="stock_quantity" id="stockQuantity" required></div><div class="field"><label>Fecha de producción *</label><input type="date" name="production_date" id="stockProductionDate" required></div>
<div class="field"><label>Número de lote *</label><input name="lot_number" id="stockLot" required placeholder="Ej. LOT-2026-001"></div><div class="field"><label>Costo unitario *</label><input type="number" min="0" step="0.01" name="production_unit_cost" id="stockProductionCost" required></div>
<div class="modal-actions"><button class="secondary" type="button" data-close-stock>Cancelar</button><button class="primary">Guardar registro</button></div></form></dialog>
<dialog id="categoryModal"><div class="modal-head"><h3>Nueva categoría</h3><button class="close" type="button" data-close-category>×</button></div><form class="form" method="post"><input type="hidden" name="action" value="save_category"><div class="field full"><label>Nombre de la categoría *</label><input name="new_category" id="newCategoryName" required placeholder="Ej. Materia prima"><small class="muted">La categoría quedará disponible para futuros productos.</small></div><div class="modal-actions"><button class="secondary" type="button" data-close-category>Cancelar</button><button class="primary">Guardar categoría</button></div></form></dialog>
<dialog id="materialPicker"><div class="modal-head"><div><h3>Agregar insumo</h3><span class="muted">Busca por SKU, nombre o categoría.</span></div><button class="close" type="button" data-close-picker>×</button></div><div class="picker-body"><input id="materialSearch" placeholder="Buscar material..."><div id="materialResults"><?php foreach ($items as $item): ?><button type="button" class="material-option" data-id="<?= esc($item['id']) ?>" data-name="<?= esc($item['name']) ?>" data-sku="<?= esc($item['sku']) ?>" data-unit="<?= esc($item['unit']) ?>" data-cost="<?= esc(realUnitCost($item)) ?>"><strong><?= esc($item['sku']) ?></strong><span><?= esc($item['name']) ?></span><small><?= esc($item['category'] ?? '') ?> · $<?= number_format(realUnitCost($item), 4) ?>/<?= esc($item['unit']) ?></small></button><?php endforeach; ?></div></div></dialog>
<script>
const modal=document.getElementById('modal'),form=modal.querySelector('form'),fields=['id','category','sku','name','entryDate','producerCost','quantity','unit'];
const categoryInput=document.getElementById('category'),categoryNames=<?= json_encode($categories, JSON_UNESCAPED_UNICODE) ?>,categorySelect=document.createElement('select');categorySelect.name='category';categorySelect.id='category';categorySelect.required=true;categorySelect.innerHTML='<option value="">Selecciona una categoría</option>'+categoryNames.map(c=>'<option value="'+c.replace(/"/g,'&quot;')+'">'+c+'</option>').join('');categoryInput.replaceWith(categorySelect);const categoryControl=document.createElement('div');categoryControl.className='category-control';categorySelect.parentNode.insertBefore(categoryControl,categorySelect);categoryControl.appendChild(categorySelect);const categoryButton=document.createElement('button');categoryButton.type='button';categoryButton.className='secondary';categoryButton.id='newCategory';categoryButton.textContent='+ Nueva';categoryControl.appendChild(categoryButton);
function openForm(item=null){form.reset();document.getElementById('title').textContent=item?'Editar registro de almacén':'Nuevo registro de almacén';fields.forEach(k=>{if(item&&item[k]!==undefined)document.getElementById(k).value=item[k]});modal.showModal();document.getElementById('sku').focus()}
document.getElementById('new').onclick=()=>openForm();document.querySelectorAll('.edit').forEach(b=>b.onclick=()=>openForm(JSON.parse(b.dataset.item)));document.querySelectorAll('[data-close]').forEach(b=>b.onclick=()=>modal.close());modal.onclick=e=>{if(e.target===modal)modal.close()};
const stockModal=document.getElementById('stockModal'),stockForm=stockModal.querySelector('form');function openStock(item=null){stockForm.reset();if(item){document.getElementById('stockId').value=item.stockId;document.getElementById('stockProduct').value=item.productId;document.getElementById('stockQuantity').value=item.quantity;document.getElementById('stockProductionDate').value=item.productionDate;document.getElementById('stockLot').value=item.lot;document.getElementById('stockProductionCost').value=item.productionCost}stockModal.showModal()}document.getElementById('newStock').onclick=()=>openStock();document.querySelectorAll('.edit-stock').forEach(b=>b.onclick=()=>openStock(JSON.parse(b.dataset.item)));document.querySelectorAll('[data-close-stock]').forEach(b=>b.onclick=()=>stockModal.close());stockModal.onclick=e=>{if(e.target===stockModal)stockModal.close()};
const categoryModal=document.getElementById('categoryModal');categoryButton.onclick=()=>{categoryModal.showModal();document.getElementById('newCategoryName').focus()};document.querySelectorAll('[data-close-category]').forEach(b=>b.onclick=()=>categoryModal.close());categoryModal.onclick=e=>{if(e.target===categoryModal)categoryModal.close()};
const picker=document.getElementById('materialPicker'), pickerSearch=document.getElementById('materialSearch'), recipeLines=document.getElementById('recipeLines');
function materialOption(item){const option=document.createElement('button');option.type='button';option.className='material-option';option.dataset.id=item.id;option.dataset.name=item.name;option.dataset.sku=item.sku;option.dataset.unit=item.unit;option.dataset.cost=item.cost;option.innerHTML=`<strong>${item.sku}</strong><span>${item.name}</span><small>${item.category} · $${Number(item.cost).toFixed(4)}/${item.unit}</small>`;option.onclick=()=>addMaterialLine(item);return option}
function addMaterialLine(item){const row=document.createElement('tr');row.dataset.line='';row.innerHTML=`<td><input type="hidden" name="line_material[]" value="${item.id}"><strong>${item.sku}</strong></td><td class="name">${item.name}</td><td><input class="line-standard" name="line_standard[]" type="number" min="0" step="0.001" value="1"></td><td>${item.unit}</td><td>$${Number(item.cost).toFixed(4)}</td><td><input class="line-production" name="line_production[]" type="number" min="0" step="0.001" value="1"></td><td class="line-total">$${Number(item.cost).toFixed(2)}</td><td><button class="remove-line" type="button">×</button></td>`;recipeLines.querySelector('.new-line').before(row);picker.close();bindCostRows();calculateCosts()}
async function loadMaterials(){const query=encodeURIComponent(pickerSearch.value.trim());const results=document.getElementById('materialResults');results.innerHTML='<p class="muted">Cargando insumos...</p>';try{const response=await fetch(`index.php?ajax=materials&q=${query}`,{headers:{Accept:'application/json'}});const items=await response.json();results.innerHTML='';if(!items.length){results.innerHTML='<p class="muted">No se encontraron insumos.</p>';return}items.forEach(item=>results.appendChild(materialOption(item)))}catch(error){results.innerHTML='<p class="muted">No fue posible cargar los insumos.</p>'}}
function openPicker(){picker.showModal();pickerSearch.value='';loadMaterials();pickerSearch.focus()}
let materialSearchTimer;pickerSearch?.addEventListener('input',()=>{clearTimeout(materialSearchTimer);materialSearchTimer=setTimeout(loadMaterials,250)});document.getElementById('openMaterialPicker')?.addEventListener('click',openPicker);document.getElementById('openMaterialPickerRow')?.addEventListener('click',openPicker);document.querySelector('[data-close-picker]')?.addEventListener('click',()=>picker.close());
function bindCostRows(){document.querySelectorAll('.remove-line').forEach(button=>button.onclick=()=>{button.closest('tr').remove();calculateCosts();});document.querySelectorAll('.line-standard,.line-production').forEach(input=>input.oninput=calculateCosts)}
function calculateCosts(){let materialsTotal=0;document.querySelectorAll('tr[data-line]').forEach(row=>{const production=Number(row.querySelector('.line-production')?.value||0), cost=Number(row.children[4]?.textContent.replace('$','')||0), total=production*cost;materialsTotal+=total;row.querySelector('.line-total').textContent=`$${total.toFixed(2)}`});const operating=materialsTotal*(Number(document.querySelector('[name="operating_pct"]')?.value||0)/100), production=materialsTotal+operating, quantity=Number(document.querySelector('[name="production_qty"]')?.value||0), unit=quantity?production/quantity:0, sale=Number(document.querySelector('[name="sale_price"]')?.value||0);document.getElementById('materialsTotal').textContent=`$${materialsTotal.toFixed(2)}`;document.getElementById('summaryMaterials').textContent=`$${materialsTotal.toFixed(2)}`;document.getElementById('summaryOperating').textContent=`$${operating.toFixed(2)}`;document.getElementById('summaryProduction').textContent=`$${production.toFixed(2)}`;document.getElementById('summaryUnit').textContent=`$${unit.toFixed(2)}`;document.getElementById('summaryUtility').textContent=`$${(sale-production).toFixed(2)}`}
const unitLabels=<?= json_encode($units, JSON_UNESCAPED_UNICODE) ?>;
function unitSelect(selected){return '<select class="line-unit" name="line_unit[]">'+Object.entries(unitLabels).map(([value,label])=>`<option value="${value}" ${value===selected?'selected':''}>${label}</option>`).join('')+'</select>'}
document.querySelectorAll('tr[data-line]').forEach(row=>{const cell=row.children[3], current=Object.entries(unitLabels).find(([,label])=>label===cell.textContent.trim())?.[0]||cell.textContent.trim();cell.innerHTML=unitSelect(current)});
new MutationObserver(()=>document.querySelectorAll('tr[data-line]').forEach(row=>{const cell=row.children[3];if(cell&&!cell.querySelector('select'))cell.innerHTML=unitSelect(cell.textContent.trim())})).observe(recipeLines,{childList:true});
document.querySelectorAll('[name="operating_pct"],[name="production_qty"],[name="sale_price"]').forEach(input=>input.addEventListener('input',calculateCosts));bindCostRows();
document.querySelector('.recipe-selector select')?.addEventListener('change',event=>{location.href='?recipe='+event.target.value+'#costos'});
document.getElementById('newRecipe')?.addEventListener('click',()=>{document.querySelector('[name="recipe_id"]').value='';document.querySelector('[name="recipe_name"]').value='';document.querySelector('[name="recipe_description"]').value='';document.querySelector('[name="production_qty"]').value=1;document.querySelector('[name="sale_price"]').value=0;document.querySelector('[name="operating_pct"]').value=0;document.querySelector('[name="instructions"]').value='';document.querySelectorAll('tr[data-line]').forEach(row=>row.remove());calculateCosts();document.querySelector('[name="recipe_name"]').focus()});
document.getElementById('newRecipeTop')?.addEventListener('click',()=>document.getElementById('newRecipe')?.click());
document.querySelectorAll('.recipe-catalog a.action').forEach(link=>{if(!link.href.includes('edit=1'))link.href=link.href.replace('#costos','&edit=1#costos')});
const isEditing= new URLSearchParams(location.search).has('edit')||new URLSearchParams(location.search).has('new_recipe');if(!isEditing){document.querySelector('.cost-editor')?.style.setProperty('display','none');document.querySelector('.cost-editor')?.previousElementSibling?.style.setProperty('display','none');}else{document.querySelector('.recipe-catalog')?.style.setProperty('display','none');}
const recipeTypeMap=<?= json_encode(array_column($recipes,'type','id'), JSON_UNESCAPED_UNICODE) ?>;const recipeTable=document.querySelector('.recipe-catalog table');if(recipeTable){const header=recipeTable.querySelector('thead tr'),typeHeader=document.createElement('th');typeHeader.textContent='Tipo';header.insertBefore(typeHeader,header.lastElementChild);recipeTable.querySelectorAll('tbody tr').forEach(row=>{const link=row.querySelector('a.action');if(!link)return;const recipeKey=new URL(link.href).searchParams.get('recipe'),type=recipeTypeMap[recipeKey]||'receta',cell=document.createElement('td');cell.innerHTML=`<span style="display:inline-block;padding:4px 9px;border-radius:999px;background:${type==='platillo'?'#fff0d8':'#e6f6ef'};color:${type==='platillo'?'#9a5b00':'#176b3b'};font-size:11px;font-weight:800;text-transform:uppercase">${type}</span>`;row.insertBefore(cell,row.lastElementChild)})}
if(isEditing){document.querySelector('.recipe-fields')?.insertAdjacentHTML('afterbegin',`<label>Tipo de elemento<select name="recipe_type"><option value="receta" <?= ($currentRecipe['type'] ?? 'receta') === 'receta' ? 'selected' : '' ?>>Receta</option><option value="platillo" <?= ($currentRecipe['type'] ?? '') === 'platillo' ? 'selected' : '' ?>>Platillo</option></select></label>`)}
document.getElementById('newRecipeTop')?.addEventListener('click',()=>{if(!document.getElementById('newRecipe'))location.href='?new_recipe=1#costos'});
const recipeEditor=document.querySelector('form.cost-editor');if(recipeEditor)recipeEditor.id='recipeEditorForm';const saveButton=document.querySelector('.save-costs button');if(saveButton){saveButton.setAttribute('form','recipeEditorForm');document.querySelector('.recipe-selector')?.prepend(saveButton);}
</script></body></html>
