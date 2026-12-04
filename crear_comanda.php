<?php
declare(strict_types=1);

require __DIR__ . '/app.php';

$pendingOrderMode = isset($pendingOrderMode) && $pendingOrderMode === true;
$editSaleMode = isset($editSaleMode) && $editSaleMode === true;
$returnPage = trim((string) ($_GET['return_page'] ?? ''));
if (!in_array($returnPage, ['comandas.php', 'liquidado.php', 'pendiente.php'], true)) {
    $returnPage = 'comandas.php';
}
$pageTitle = $editSaleMode ? 'Editar comanda' : ($pendingOrderMode ? 'Pendiente' : 'Crear comanda');
$activePage = $editSaleMode
    ? ($returnPage === 'pendiente.php' ? 'pendiente' : ($returnPage === 'liquidado.php' ? 'liquidado' : 'comandas'))
    : ($pendingOrderMode ? 'pendiente' : 'crear');
$products = [];
$availableSizesByProduct = [];
$neighborhoods = [];
$pendingOrders = [];
$pendingItemsBySale = [];
$editingSale = null;
$editPairs = [];
$editSaleError = '';
$editSaleId = filter_var($_GET['sale_id'] ?? null, FILTER_VALIDATE_INT);

if ($pdo) {
    try {
        ensure_size_schema($pdo);
        $products = $pdo->query(
            'SELECT p.id, p.brand, p.model, p.sale_price,
                (SELECT path FROM product_photos WHERE product_id = p.id ORDER BY id LIMIT 1) AS cover_photo
            FROM products p ORDER BY p.brand, p.model'
        )->fetchAll();
        $sizeRows = $pdo->query('SELECT product_id, size FROM product_sizes ORDER BY product_id, size')->fetchAll();
        foreach ($sizeRows as $sizeRow) {
            $availableSizesByProduct[(int) $sizeRow['product_id']][] = (string) $sizeRow['size'];
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS neighborhood_suggestions (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(150) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_neighborhood_suggestions_name (name)
            ) ENGINE=InnoDB'
        );
        $pdo->exec(
            'INSERT IGNORE INTO neighborhood_suggestions (name)
             SELECT DISTINCT neighborhood
             FROM sales
             WHERE status <> \'pending_dispatch\' AND neighborhood IS NOT NULL AND TRIM(neighborhood) <> \'\''
        );
        $neighborhoods = $pdo->query(
            'SELECT name FROM neighborhood_suggestions ORDER BY name'
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($editSaleMode) {
            if ($editSaleId === false || $editSaleId < 1) {
                $editSaleError = 'El número de comanda no es válido.';
            } else {
                $saleQuery = $pdo->prepare('SELECT * FROM sales WHERE id = ?');
                $saleQuery->execute([$editSaleId]);
                $editingSale = $saleQuery->fetch();
                if (!$editingSale) {
                    $editSaleError = 'La comanda que intentas editar ya no existe.';
                } else {
                    if ($returnPage === 'comandas.php' && $editingSale['status'] === 'pending_dispatch') {
                        $returnPage = 'pendiente.php';
                        $activePage = 'pendiente';
                    }
                    $itemQuery = $pdo->prepare(
                        'SELECT product_id, brand, model, size, ramoneado, original_size, quantity, unit_price
                        FROM sale_items WHERE sale_id = ? ORDER BY id'
                    );
                    $itemQuery->execute([$editSaleId]);
                    $editPairs = $itemQuery->fetchAll();
                    if (!$editPairs || count($editPairs) > 30) {
                        $editSaleError = 'No se puede editar esta comanda porque su detalle no es válido.';
                    }
                }
            }
        }
        if ($pendingOrderMode) {
            $pendingOrders = $pdo->query(
                "SELECT id, created_at, buyer_name, buyer_phone, address, neighborhood, total_collected
                FROM sales WHERE status = 'pending_dispatch'
                ORDER BY created_at DESC, id DESC LIMIT 1000"
            )->fetchAll();
            if ($pendingOrders) {
                $pendingIds = array_map(static function ($order) {
                    return (int) $order['id'];
                }, $pendingOrders);
                $placeholders = implode(',', array_fill(0, count($pendingIds), '?'));
                $itemQuery = $pdo->prepare(
                    'SELECT sale_id, brand, model, size, quantity
                    FROM sale_items WHERE sale_id IN (' . $placeholders . ')
                    ORDER BY sale_id DESC, id'
                );
                $itemQuery->execute($pendingIds);
                foreach ($itemQuery->fetchAll() as $item) {
                    $pendingItemsBySale[(int) $item['sale_id']][] = $item;
                }
            }
        }
    } catch (PDOException $exception) {
        $databaseError = $exception->getMessage();
    }
}

require __DIR__ . '/partials/header.php';
?>
<section class="page-heading">
    <div><p class="eyebrow"><?= $editSaleMode ? 'ACTUALIZAR PEDIDO' : ($pendingOrderMode ? 'PEDIDOS POR DESPACHAR' : 'NUEVA VENTA') ?></p><h1><?= e($editSaleMode && $editingSale ? $pageTitle . ' #' . $editSaleId : $pageTitle) ?></h1><p><?= $editSaleMode ? 'Los cambios actualizarán los totales y las estadísticas de su liquidación.' : ($pendingOrderMode ? 'Guarda aquí las comandas que todavía no se pueden despachar. Solo aparecerán en Comandas al marcarlas como despachadas.' : 'Registra cada par y los datos del domicilio.') ?></p></div>
    <a class="button button-outline" href="<?= e($editSaleMode ? $returnPage : ($pendingOrderMode ? 'comandas.php' : 'pendiente.php')) ?>"><?= $editSaleMode ? 'Volver' : ($pendingOrderMode ? 'Ver comandas' : 'Crear pendiente') ?></a>
</section>

<?php if ($editSaleMode && $editSaleError !== ''): ?>
    <div class="notice notice-error" role="alert"><?= e($editSaleError) ?></div>
<?php elseif (!$products && !$editSaleMode): ?>
    <section class="panel empty-catalog">
        <p class="empty-state">Primero agrega al menos un modelo al catálogo para crear una comanda.</p>
        <a class="button button-primary" href="catalogo.php">Ir al catálogo</a>
    </section>
<?php else: ?>
    <section class="panel order-panel">
        <div class="section-heading">
            <div><p class="eyebrow">DETALLE DEL PEDIDO</p><h2>Datos por cada par</h2></div>
        </div>
        <form action="actions.php" method="post" class="stack-form" id="sale-form">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="<?= $editSaleMode ? 'update_sale' : ($pendingOrderMode ? 'create_pending_sale' : 'create_sale') ?>">
            <?php if ($editSaleMode): ?>
                <input type="hidden" name="sale_id" value="<?= (int) $editSaleId ?>">
                <input type="hidden" name="return_page" value="<?= e($returnPage) ?>">
            <?php endif; ?>
            <label class="quantity-count">Cantidad de zapatos en el pedido
                <input id="pair-count" type="number" name="pair_count" min="1" max="30" value="<?= $editSaleMode ? count($editPairs) : 1 ?>" required>
            </label>
            <div id="pair-lines">
                <div class="pair-line" data-pair-index="0">
                    <div class="pair-heading"><strong>Par 1</strong></div>
                    <label>Nombre del zapato
                        <span class="pair-product-picker">
                            <select name="pair_product_id[]" class="pair-product" required>
                                <option value="" data-price="0">Selecciona un modelo</option>
                                <?php foreach ($products as $product): ?>
                                    <option value="<?= (int) $product['id'] ?>" data-price="<?= e($product['sale_price']) ?>" data-sizes="<?= e(implode(',', $availableSizesByProduct[(int) $product['id']] ?? [])) ?>" data-photo="<?= e($product['cover_photo'] ?? '') ?>"><?= e(trim($product['brand'] . ' ' . $product['model'])) ?> · <?= e(format_money_decimal((string) $product['sale_price'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="pair-product-image" hidden>
                                <img class="pair-product-thumbnail" alt="" hidden>
                                <span class="pair-product-image-placeholder" hidden>Sin foto</span>
                            </span>
                        </span>
                    </label>
                    <label>Precio de venta por par
                        <input type="number" name="pair_price[]" class="pair-price" min="0.01" max="99999999.99" step="0.01" value="" placeholder="Selecciona un modelo" required>
                    </label>
                    <fieldset class="size-field">
                        <legend>Talla vendida</legend>
                        <p class="form-hint">Verde: disponible para vender. Gris: no disponible.</p>
                        <div class="size-options">
                            <?php foreach (shoe_sizes() as $size): ?>
                                <label class="size-option unavailable"><input class="sold-size" type="radio" name="pair_size[0]" value="<?= $size ?>" disabled required><span><?= $size ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <div class="pair-ramoneado-row">
                        <label>Ramoneado
                            <select name="pair_ramoneado[]" class="pair-ramoneado" required>
                                <option value="0">No</option>
                                <option value="1">Sí</option>
                            </select>
                        </label>
                        <fieldset class="original-size-field" hidden>
                            <legend>Talla original solicitada (no disponible)</legend>
                            <div class="size-options original-size-options">
                                <?php foreach (shoe_sizes() as $size): ?>
                                    <label class="size-option unavailable"><input class="original-size" type="radio" name="pair_original_size[0]" value="<?= $size ?>" disabled><span><?= $size ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <p class="ramoneado-summary" hidden></p>
                    </div>
                </div>
            </div>
            <template id="pair-template">
                <div class="pair-line" data-pair-index="__INDEX__">
                    <div class="pair-heading"><strong>Par __NUMBER__</strong></div>
                    <label>Nombre del zapato
                        <span class="pair-product-picker">
                            <select name="pair_product_id[]" class="pair-product" required>
                                <option value="" data-price="0">Selecciona un modelo</option>
                                <?php foreach ($products as $product): ?>
                                    <option value="<?= (int) $product['id'] ?>" data-price="<?= e($product['sale_price']) ?>" data-sizes="<?= e(implode(',', $availableSizesByProduct[(int) $product['id']] ?? [])) ?>" data-photo="<?= e($product['cover_photo'] ?? '') ?>"><?= e(trim($product['brand'] . ' ' . $product['model'])) ?> · <?= e(format_money_decimal((string) $product['sale_price'])) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="pair-product-image" hidden>
                                <img class="pair-product-thumbnail" alt="" hidden>
                                <span class="pair-product-image-placeholder" hidden>Sin foto</span>
                            </span>
                        </span>
                    </label>
                    <label>Precio de venta por par
                        <input type="number" name="pair_price[]" class="pair-price" min="0.01" max="99999999.99" step="0.01" value="" placeholder="Selecciona un modelo" required>
                    </label>
                    <fieldset class="size-field">
                        <legend>Talla vendida</legend>
                        <p class="form-hint">Verde: disponible para vender. Gris: no disponible.</p>
                        <div class="size-options">
                            <?php foreach (shoe_sizes() as $size): ?>
                                <label class="size-option unavailable"><input class="sold-size" type="radio" name="pair_size[__INDEX__]" value="<?= $size ?>" disabled required><span><?= $size ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <div class="pair-ramoneado-row">
                        <label>Ramoneado
                            <select name="pair_ramoneado[]" class="pair-ramoneado" required>
                                <option value="0">No</option>
                                <option value="1">Sí</option>
                            </select>
                        </label>
                        <fieldset class="original-size-field" hidden>
                            <legend>Talla original solicitada (no disponible)</legend>
                            <div class="size-options original-size-options">
                                <?php foreach (shoe_sizes() as $size): ?>
                                    <label class="size-option unavailable"><input class="original-size" type="radio" name="pair_original_size[__INDEX__]" value="<?= $size ?>" disabled><span><?= $size ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                        <p class="ramoneado-summary" hidden></p>
                    </div>
                </div>
            </template>
            <div class="field-row">
                <label>Lo cobrado del domicilio
                    <input id="delivery-fee" type="number" name="delivery_fee" min="0" max="99999999.99" step="0.01" value="<?= $editSaleMode && $editingSale ? e(money_value_for_input((string) $editingSale['delivery_fee'])) : '0' ?>" required data-clear-zero>
                </label>
                <label>Costo real del domicilio
                    <input id="delivery-cost" type="number" name="delivery_cost" min="0" max="99999999.99" step="0.01" value="<?= $editSaleMode && $editingSale ? e(money_value_for_input((string) $editingSale['delivery_cost'])) : '0' ?>" required data-clear-zero>
                </label>
            </div>
            <div class="field-row">
                <label>Nombre de la persona que compra
                    <input type="text" name="buyer_name" maxlength="150" autocomplete="name" value="<?= $editSaleMode && $editingSale ? e($editingSale['buyer_name']) : '' ?>" aria-describedby="buyer-name-hint" required>
                    <small id="buyer-name-hint" class="form-hint">Puedes escribir solo el nombre, sin apellido.</small>
                </label>
                <label>Número de celular
                    <input type="tel" name="buyer_phone" maxlength="30" autocomplete="tel" pattern="[0-9+().\-\s]{7,30}" value="<?= $editSaleMode && $editingSale ? e($editingSale['buyer_phone']) : '' ?>" required>
                </label>
            </div>
            <div class="field-row">
                <label>Dirección de domicilio
                    <input type="text" name="address" maxlength="255" value="<?= $editSaleMode && $editingSale ? e($editingSale['address']) : '' ?>" required>
                </label>
                <label>Barrio
                    <input type="text" name="neighborhood" list="neighborhood-suggestions" maxlength="150" autocomplete="off" value="<?= $editSaleMode && $editingSale ? e($editingSale['neighborhood']) : '' ?>" required>
                    <datalist id="neighborhood-suggestions">
                        <?php foreach ($neighborhoods as $neighborhood): ?>
                            <option value="<?= e($neighborhood) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </label>
            </div>
            <div class="order-totals">
                <div><span>Total de venta</span><strong id="sale-subtotal">$0</strong></div>
                <label>Total de venta + domicilio
                    <input id="total-collected" type="number" name="total_collected" min="0.01" max="9999999999.99" step="0.01" value="<?= $editSaleMode && $editingSale ? e(money_value_for_input((string) $editingSale['total_collected'])) : '0' ?>"<?= $editSaleMode ? ' data-manual="true"' : '' ?> required data-clear-zero>
                </label>
                <button class="text-link" type="button" id="reset-total">Recalcular total</button>
            </div>
            <p class="form-hint">El precio de cada par comienza con el valor del catálogo y puedes cambiarlo sin modificar el catálogo. El total se calcula con esos precios y el domicilio; puedes ajustarlo. La ganancia resta el costo de compra de cada par y el costo real del domicilio. Ramoneado es solo informativo.</p>
            <button class="button button-primary" type="submit"><?= $editSaleMode ? 'Guardar cambios' : ($pendingOrderMode ? 'Guardar pendiente' : 'Guardar comanda') ?></button>
        </form>
    </section>
    <?php if ($editSaleMode): ?>
        <script type="application/json" id="initial-pairs"><?= json_encode(array_map(static function ($pair) {
            return [
                'product_id' => $pair['product_id'] === null ? 'legacy' : (string) $pair['product_id'],
                'brand' => (string) $pair['brand'],
                'model' => (string) $pair['model'],
                'size' => (string) $pair['size'],
                'ramoneado' => (string) $pair['ramoneado'],
                'original_size' => $pair['original_size'] === null ? '' : (string) $pair['original_size'],
                'price' => money_value_for_input((string) $pair['unit_price']),
            ];
        }, $editPairs), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php endif; ?>
<?php endif; ?>
<?php if ($pendingOrderMode): ?>
    <section class="panel">
        <div class="section-heading">
            <div><p class="eyebrow">SIN DESPACHAR</p><h2>Comandas pendientes (<?= count($pendingOrders) ?>)</h2></div>
        </div>
        <?php if (!$pendingOrders): ?>
            <p class="empty-state">No hay comandas pendientes por despachar.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Comanda</th><th>Comprador y domicilio</th><th>Detalle</th><th>Total cobrado</th><th>Acción</th></tr></thead>
                    <tbody>
                    <?php foreach ($pendingOrders as $order): ?>
                        <tr>
                            <td>#<?= (int) $order['id'] ?><br><small><?= e(date('d/m/Y H:i', strtotime($order['created_at']))) ?></small></td>
                            <td>
                                <strong><?= e($order['buyer_name']) ?></strong><br>
                                <?= e($order['buyer_phone']) ?><br>
                                <?= e($order['address']) ?>, <?= e($order['neighborhood']) ?>
                            </td>
                            <td>
                                <?php foreach ($pendingItemsBySale[(int) $order['id']] ?? [] as $item): ?>
                                    <div><?= e(trim($item['brand'] . ' ' . $item['model'])) ?> · Talla <?= e($item['size']) ?> · ×<?= (int) $item['quantity'] ?></div>
                                <?php endforeach; ?>
                            </td>
                            <td><?= e(format_money_decimal((string) $order['total_collected'])) ?></td>
                            <td>
                                <a class="button button-outline button-small" href="editar_comanda.php?sale_id=<?= (int) $order['id'] ?>&amp;return_page=pendiente.php">Editar</a>
                                <form action="actions.php" method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                    <input type="hidden" name="action" value="dispatch_pending_sale">
                                    <input type="hidden" name="sale_id" value="<?= (int) $order['id'] ?>">
                                    <button class="button button-primary button-small" type="submit">DESPACHADO</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
