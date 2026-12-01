<?php
declare(strict_types=1);

require __DIR__ . '/app.php';

$pageTitle = 'Crear comanda';
$activePage = 'crear';
$products = [];
$availableSizesByProduct = [];
$neighborhoods = [];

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
             WHERE neighborhood IS NOT NULL AND TRIM(neighborhood) <> \'\''
        );
        $neighborhoods = $pdo->query(
            'SELECT name FROM neighborhood_suggestions ORDER BY name'
        )->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $exception) {
        $databaseError = $exception->getMessage();
    }
}

require __DIR__ . '/partials/header.php';
?>
<section class="page-heading">
    <div><p class="eyebrow">NUEVA VENTA</p><h1>Crear comanda</h1><p>Registra cada par y los datos del domicilio.</p></div>
    <a class="button button-outline" href="comandas.php">Ver comandas</a>
</section>

<?php if (!$products): ?>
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
            <input type="hidden" name="action" value="create_sale">
            <label class="quantity-count">Cantidad de zapatos en el pedido
                <input id="pair-count" type="number" name="pair_count" min="1" max="30" value="1" required>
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
                    <input id="delivery-fee" type="number" name="delivery_fee" min="0" max="99999999.99" step="0.01" value="0" required data-clear-zero>
                </label>
                <label>Costo real del domicilio
                    <input id="delivery-cost" type="number" name="delivery_cost" min="0" max="99999999.99" step="0.01" value="0" required data-clear-zero>
                </label>
            </div>
            <div class="field-row">
                <label>Nombre de la persona que compra
                    <input type="text" name="buyer_name" maxlength="150" autocomplete="name" required>
                </label>
                <label>Número de celular
                    <input type="tel" name="buyer_phone" maxlength="30" autocomplete="tel" pattern="[0-9+().\-\s]{7,30}" required>
                </label>
            </div>
            <div class="field-row">
                <label>Dirección de domicilio
                    <input type="text" name="address" maxlength="255" required>
                </label>
                <label>Barrio
                    <input type="text" name="neighborhood" list="neighborhood-suggestions" maxlength="150" autocomplete="off" required>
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
                    <input id="total-collected" type="number" name="total_collected" min="0.01" max="9999999999.99" step="0.01" value="0" required data-clear-zero>
                </label>
                <button class="text-link" type="button" id="reset-total">Recalcular total</button>
            </div>
            <p class="form-hint">El precio de cada par comienza con el valor del catálogo y puedes cambiarlo sin modificar el catálogo. El total se calcula con esos precios y el domicilio; puedes ajustarlo. La ganancia resta el costo de compra de cada par y el costo real del domicilio. Ramoneado es solo informativo.</p>
            <button class="button button-primary" type="submit">Guardar comanda</button>
        </form>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
