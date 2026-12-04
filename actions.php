<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
require __DIR__ . '/liquidation_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_to('index.php');
}

$action = (string) ($_POST['action'] ?? '');
$pendingActions = ['create_pending_sale', 'dispatch_pending_sale'];
$redirectPage = in_array($action, ['save_product', 'delete_product', 'delete_photo'], true)
    ? 'catalogo.php'
    : (in_array(
        $action,
        ['create_sale', 'update_sale_status', 'update_liquidation_status', 'delete_sale'],
        true
    ) ? 'comandas.php' : 'index.php');
if ($action === 'create_sale') {
    $redirectPage = 'crear_comanda.php';
}
if (in_array($action, $pendingActions, true)) {
    $redirectPage = 'pendiente.php';
}
if ($action === 'update_sale') {
    $returnPage = trim((string) ($_POST['return_page'] ?? ''));
    $redirectPage = in_array($returnPage, ['comandas.php', 'liquidado.php', 'pendiente.php'], true)
        ? $returnPage
        : 'comandas.php';
}
if ($action === 'finalize_liquidation') {
    $redirectPage = 'calculo_liquidacion.php';
}
if ($action === 'update_liquidation_status' && ($_POST['return_page'] ?? '') === 'liquidado.php') {
    $redirectPage = 'liquidado.php';
}
if ($action === 'finalize_liquidation') {
    $redirectPage = 'calculo_liquidacion.php';
}
$offlineOperationId = trim((string) ($_SERVER['HTTP_X_OFFLINE_OPERATION_ID'] ?? ''));
$offlineSync = $offlineOperationId !== '';
$operationError = null;
$photosToRemove = [];
$newPhotos = [];

try {
    if (!$pdo) {
        throw new RuntimeException('No se pudo conectar con la base de datos.');
    }
    if ($offlineSync) {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $offlineOperationId)) {
            throw new RuntimeException('El identificador de sincronización no es válido.');
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS offline_operation_receipts (
                operation_id CHAR(36) NOT NULL,
                action VARCHAR(40) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (operation_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $receipt = $pdo->prepare('SELECT action FROM offline_operation_receipts WHERE operation_id = ?');
        $receipt->execute([$offlineOperationId]);
        $receivedAction = $receipt->fetchColumn();
        if ($receivedAction !== false) {
            header('Content-Type: application/json; charset=utf-8');
            if ($receivedAction !== $action) {
                http_response_code(409);
                echo json_encode(['ok' => false, 'message' => 'El identificador ya se usó para otra operación.']);
                exit;
            }
            echo json_encode(['ok' => true, 'redirect' => $redirectPage]);
            exit;
        }
    }
    $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        throw new RuntimeException('La sesión del formulario venció. Actualiza la página e inténtalo de nuevo.');
    }
    if (in_array($action, ['save_product', 'create_sale', 'create_pending_sale', 'update_sale', 'finalize_liquidation'], true)) {
        ensure_size_schema($pdo);
    }
    if (in_array($action, ['create_sale', 'create_pending_sale', 'update_sale'], true)) {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS neighborhood_suggestions (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name VARCHAR(150) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_neighborhood_suggestions_name (name)
            ) ENGINE=InnoDB'
        );
    }
    if ($offlineSync) {
        $pdo->beginTransaction();
    }

    if ($action === 'save_product') {
        $id = (int) ($_POST['id'] ?? 0);
        $brand = trim((string) ($_POST['brand'] ?? ''));
        $model = trim((string) ($_POST['model'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $cost = money_to_cents((string) ($_POST['cost_price'] ?? ''));
        $price = money_to_cents((string) ($_POST['sale_price'] ?? ''));
        $availableSizes = $_POST['available_sizes'] ?? [];

        if ($model === '' || $cost > 9999999999 || $price <= 0 || $price > 9999999999) {
            throw new RuntimeException('El nombre del modelo y un precio de venta mayor que cero son obligatorios.');
        }
        if (!is_array($availableSizes)) {
            throw new RuntimeException('Selecciona tallas disponibles válidas.');
        }
        $allowedSizes = array_map('strval', shoe_sizes());
        foreach ($availableSizes as $availableSize) {
            if (!is_string($availableSize) || !in_array($availableSize, $allowedSizes, true)) {
                throw new RuntimeException('Selecciona tallas disponibles válidas.');
            }
        }
        if (count(array_unique($availableSizes)) !== count($availableSizes)) {
            throw new RuntimeException('No repitas tallas disponibles.');
        }

        $newPhotos = prepare_photo_uploads($_FILES['photos'] ?? []);
        try {
            if (!$offlineSync) {
                $pdo->beginTransaction();
            }
            if ($id > 0) {
                $statement = $pdo->prepare(
                    'UPDATE products SET brand = ?, model = ?, description = ?, cost_price = ?, sale_price = ? WHERE id = ?'
                );
                $statement->execute([$brand, $model, $description, cents_to_decimal($cost), cents_to_decimal($price), $id]);
                if ($statement->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT id FROM products WHERE id = ?');
                    $exists->execute([$id]);
                    if (!$exists->fetch()) {
                        throw new RuntimeException('El modelo que intentas editar ya no existe.');
                    }
                }
                $message = 'Modelo actualizado correctamente.';
            } else {
                $statement = $pdo->prepare(
                    'INSERT INTO products (brand, model, description, cost_price, sale_price) VALUES (?, ?, ?, ?, ?)'
                );
                $statement->execute([$brand, $model, $description, cents_to_decimal($cost), cents_to_decimal($price)]);
                $id = (int) $pdo->lastInsertId();
                $message = 'Modelo agregado correctamente.';
            }

            $deleteSizes = $pdo->prepare('DELETE FROM product_sizes WHERE product_id = ?');
            $deleteSizes->execute([$id]);
            $insertSize = $pdo->prepare('INSERT INTO product_sizes (product_id, size) VALUES (?, ?)');
            foreach ($availableSizes as $availableSize) {
                $insertSize->execute([$id, (int) $availableSize]);
            }

            if ($newPhotos) {
                $photoStatement = $pdo->prepare('INSERT INTO product_photos (product_id, path) VALUES (?, ?)');
                foreach ($newPhotos as $path) {
                    $photoStatement->execute([$id, $path]);
                }
            }
            if (!$offlineSync) {
                $pdo->commit();
            }
            set_flash('success', $message);
        } catch (PDOException $exception) {
            if (!$offlineSync && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            remove_photo_files($newPhotos);
            if ($exception->getCode() === '23000') {
                throw new RuntimeException('Ya existe un registro con esa marca y ese modelo.');
            }
            throw $exception;
        } catch (Throwable $exception) {
            if (!$offlineSync && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            remove_photo_files($newPhotos);
            throw $exception;
        }
    } elseif ($action === 'delete_product') {
        $id = (int) ($_POST['id'] ?? 0);
        $statement = $pdo->prepare('SELECT path FROM product_photos WHERE product_id = ?');
        $statement->execute([$id]);
        $photos = $statement->fetchAll(PDO::FETCH_COLUMN);
        $delete = $pdo->prepare('DELETE FROM products WHERE id = ?');
        $delete->execute([$id]);
        if ($delete->rowCount() === 0) {
            throw new RuntimeException('El modelo ya no existe.');
        }
        if ($offlineSync) {
            $photosToRemove = $photos;
        } else {
            remove_photo_files($photos);
        }
        set_flash('success', 'Modelo eliminado. Las ventas anteriores se conservaron.');
    } elseif ($action === 'delete_photo') {
        $photoId = (int) ($_POST['photo_id'] ?? 0);
        $statement = $pdo->prepare('SELECT path FROM product_photos WHERE id = ?');
        $statement->execute([$photoId]);
        $path = $statement->fetchColumn();
        if ($path === false) {
            throw new RuntimeException('La foto ya no existe.');
        }
        $delete = $pdo->prepare('DELETE FROM product_photos WHERE id = ?');
        $delete->execute([$photoId]);
        if ($offlineSync) {
            $photosToRemove[] = $path;
        } else {
            remove_photo_files([$path]);
        }
        set_flash('success', 'Foto eliminada.');
    } elseif ($action === 'create_sale' || $action === 'create_pending_sale' || $action === 'update_sale') {
        $pairCount = filter_var($_POST['pair_count'] ?? null, FILTER_VALIDATE_INT);
        $productIds = $_POST['pair_product_id'] ?? [];
        $priceValues = $_POST['pair_price'] ?? [];
        $sizes = $_POST['pair_size'] ?? [];
        $originalSizes = $_POST['pair_original_size'] ?? [];
        $ramoneadoValues = $_POST['pair_ramoneado'] ?? [];
        if ($pairCount === false || $pairCount < 1 || $pairCount > 30) {
            throw new RuntimeException('La cantidad debe estar entre 1 y 30 pares.');
        }
        if (!is_array($productIds) || !is_array($priceValues) || !is_array($sizes) || !is_array($originalSizes) || !is_array($ramoneadoValues) ||
            count($productIds) !== $pairCount || count($priceValues) !== $pairCount ||
            count($sizes) !== $pairCount || count($ramoneadoValues) !== $pairCount) {
            throw new RuntimeException('Completa modelo, talla y Ramoneado para cada par.');
        }
        foreach ($originalSizes as $originalSizeIndex => $originalSizeValue) {
            if (!is_int($originalSizeIndex) || $originalSizeIndex < 0 || $originalSizeIndex >= $pairCount ||
                !is_string($originalSizeValue)) {
                throw new RuntimeException('Revisa la talla original de cada par.');
            }
        }

        $address = trim((string) ($_POST['address'] ?? ''));
        $neighborhood = trim((string) ($_POST['neighborhood'] ?? ''));
        $buyerName = trim((string) ($_POST['buyer_name'] ?? ''));
        $buyerPhone = trim((string) ($_POST['buyer_phone'] ?? ''));
        $phoneDigits = preg_replace('/\D+/', '', $buyerPhone);
        if ($address === '' || $neighborhood === '') {
            throw new RuntimeException('La dirección y el barrio son obligatorios.');
        }
        if ($buyerName === '' || $buyerPhone === '' || strlen($buyerPhone) > 30 ||
            !preg_match('/^[0-9+().\-\s]+$/', $buyerPhone) || strlen($phoneDigits) < 7 || strlen($phoneDigits) > 20) {
            throw new RuntimeException('Escribe un nombre (puede ser solo el nombre, sin apellido) y un celular válido.');
        }

        $deliveryFee = money_to_cents((string) ($_POST['delivery_fee'] ?? '0'));
        $deliveryCost = money_to_cents((string) ($_POST['delivery_cost'] ?? '0'));
        if ($deliveryFee > 9999999999 || $deliveryCost > 9999999999) {
            throw new RuntimeException('El valor del domicilio no puede superar 99,999,999.99.');
        }
        $collectedInput = trim((string) ($_POST['total_collected'] ?? ''));
        $totalCollectedInput = $collectedInput === '' ? null : money_to_cents($collectedInput);
        $pairs = [];
        $products = [];
        $productAvailableSizes = [];
        $editSaleId = null;
        $originalSale = null;
        $originalItems = [];
        if ($action === 'update_sale') {
            $editSaleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
            if ($editSaleId === false || $editSaleId < 1) {
                throw new RuntimeException('Selecciona una comanda válida para editar.');
            }
        }
        if (!$offlineSync) {
            $pdo->beginTransaction();
        }
        try {
            if ($action === 'update_sale') {
                $selectSale = $pdo->prepare('SELECT id, status FROM sales WHERE id = ? FOR UPDATE');
                $selectSale->execute([$editSaleId]);
                $originalSale = $selectSale->fetch();
                if (!$originalSale) {
                    throw new RuntimeException('La comanda que intentas editar ya no existe.');
                }
                $selectOriginalItems = $pdo->prepare(
                    'SELECT product_id, brand, model, size, ramoneado, original_size, unit_cost
                    FROM sale_items WHERE sale_id = ? ORDER BY id FOR UPDATE'
                );
                $selectOriginalItems->execute([$editSaleId]);
                $originalItems = $selectOriginalItems->fetchAll();
            }
            $selectProduct = $pdo->prepare('SELECT id, brand, model, cost_price, sale_price FROM products WHERE id = ? FOR UPDATE');
            $selectSizes = $pdo->prepare('SELECT size FROM product_sizes WHERE product_id = ?');
            for ($index = 0; $index < $pairCount; $index++) {
                $rawProductId = $productIds[$index] ?? null;
                $preservesDeletedProduct = $action === 'update_sale' &&
                    $rawProductId === 'legacy' &&
                    isset($originalItems[$index]) &&
                    $originalItems[$index]['product_id'] === null;
                $productId = $preservesDeletedProduct
                    ? 0
                    : filter_var($rawProductId, FILTER_VALIDATE_INT);
                $priceInput = trim((string) ($priceValues[$index] ?? ''));
                $priceCents = $priceInput === '' ? null : money_to_cents($priceInput);
                $size = (string) ($sizes[$index] ?? '');
                $originalSize = $originalSizes[$index] ?? '';
                $ramoneado = (string) ($ramoneadoValues[$index] ?? '');
                if ((!$preservesDeletedProduct && ($productId === false || $productId < 1)) ||
                    !in_array($size, array_map('strval', shoe_sizes()), true) ||
                    !in_array($ramoneado, ['0', '1'], true)) {
                    throw new RuntimeException('Revisa el modelo, la talla y el dato de Ramoneado de cada par.');
                }
                if ($priceCents === null || $priceCents <= 0 || $priceCents > 9999999999) {
                    throw new RuntimeException('El precio de venta debe ser mayor que cero en cada par.');
                }

                if ($preservesDeletedProduct) {
                    $products[0] = [
                        'id' => null,
                        'brand' => $originalItems[$index]['brand'],
                        'model' => $originalItems[$index]['model'],
                        'cost_price' => $originalItems[$index]['unit_cost'],
                    ];
                    $productAvailableSizes[0] = [];
                } elseif (!isset($products[$productId])) {
                    $selectProduct->execute([$productId]);
                    $product = $selectProduct->fetch();
                    if (!$product) {
                        throw new RuntimeException('Uno de los modelos seleccionados ya no existe.');
                    }
                    $products[$productId] = $product;
                    $selectSizes->execute([$productId]);
                    $productAvailableSizes[$productId] = array_map('strval', $selectSizes->fetchAll(PDO::FETCH_COLUMN));
                }
                if (!in_array($size, $productAvailableSizes[$productId], true)) {
                    $preservesHistoricalProduct = $action === 'update_sale' &&
                        isset($originalItems[$index]) &&
                        ($preservesDeletedProduct ||
                            ($originalItems[$index]['product_id'] !== null &&
                                (int) $originalItems[$index]['product_id'] === $productId)) &&
                        (string) $originalItems[$index]['size'] === $size;
                    if (!$preservesHistoricalProduct) {
                        throw new RuntimeException('La talla vendida debe estar marcada como disponible para el modelo seleccionado.');
                    }
                }
                $preservesHistoricalProduct = $action === 'update_sale' &&
                    isset($originalItems[$index]) &&
                    ($preservesDeletedProduct ||
                        ($originalItems[$index]['product_id'] !== null &&
                            (int) $originalItems[$index]['product_id'] === $productId));
                $preservesHistoricalRamoneado = $preservesHistoricalProduct &&
                    (int) $originalItems[$index]['ramoneado'] === 1 &&
                    (string) $originalItems[$index]['original_size'] === $originalSize;
                if (($ramoneado === '1' &&
                        (!in_array($originalSize, array_map('strval', shoe_sizes()), true) ||
                            (in_array($originalSize, $productAvailableSizes[$productId], true) && !$preservesHistoricalRamoneado) ||
                            $originalSize === $size)) ||
                    ($ramoneado === '0' && $originalSize !== '')) {
                    throw new RuntimeException('Selecciona como talla original una talla no disponible diferente a la talla vendida.');
                }
                $pairs[] = [
                    'product' => $products[$productId],
                    'size' => $size,
                    'ramoneado' => (int) $ramoneado,
                    'original_size' => $ramoneado === '1' ? $originalSize : null,
                    'price_cents' => $priceCents,
                    'unit_cost' => $preservesHistoricalProduct
                        ? (string) $originalItems[$index]['unit_cost']
                        : (string) $products[$productId]['cost_price'],
                ];
            }

            $subtotalCents = 0;
            $costCents = 0;
            foreach ($pairs as $pair) {
                $subtotalCents += $pair['price_cents'];
                $costCents += money_to_cents($pair['unit_cost']);
            }
            $calculatedTotal = $subtotalCents + $deliveryFee;
            $totalCollected = $totalCollectedInput === null ? $calculatedTotal : $totalCollectedInput;
            if ($totalCollected <= 0) {
                throw new RuntimeException('El total cobrado debe ser mayor que cero.');
            }

            $grossProfit = $subtotalCents - $costCents;
            $netProfit = $totalCollected - $costCents - $deliveryCost;
            $pendingDispatch = $action === 'create_pending_sale';
            if ($action === 'update_sale') {
                $saleId = (int) $editSaleId;
                $updateSale = $pdo->prepare(
                    'UPDATE sales SET total = ?, gross_profit = ?, delivery_fee = ?, delivery_cost = ?,
                    total_collected = ?, net_profit = ?, buyer_name = ?, buyer_phone = ?, address = ?,
                    neighborhood = ? WHERE id = ?'
                );
                $updateSale->execute([
                    cents_to_decimal($subtotalCents),
                    cents_to_decimal($grossProfit),
                    cents_to_decimal($deliveryFee),
                    cents_to_decimal($deliveryCost),
                    cents_to_decimal($totalCollected),
                    cents_to_decimal($netProfit),
                    $buyerName,
                    $buyerPhone,
                    $address,
                    $neighborhood,
                    $saleId,
                ]);
                $deleteItems = $pdo->prepare('DELETE FROM sale_items WHERE sale_id = ?');
                $deleteItems->execute([$saleId]);
            } else {
                $insertSale = $pdo->prepare(
                    'INSERT INTO sales (total, gross_profit, delivery_fee, delivery_cost, total_collected, net_profit, buyer_name, buyer_phone, address, neighborhood, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insertSale->execute([
                    cents_to_decimal($subtotalCents),
                    cents_to_decimal($grossProfit),
                    cents_to_decimal($deliveryFee),
                    cents_to_decimal($deliveryCost),
                    cents_to_decimal($totalCollected),
                    cents_to_decimal($netProfit),
                    $buyerName,
                    $buyerPhone,
                    $address,
                    $neighborhood,
                    $pendingDispatch ? 'pending_dispatch' : 'sold',
                ]);
                $saleId = (int) $pdo->lastInsertId();
            }
            if ($action !== 'create_pending_sale' && (!$originalSale || $originalSale['status'] !== 'pending_dispatch')) {
                $insertNeighborhood = $pdo->prepare(
                    'INSERT IGNORE INTO neighborhood_suggestions (name) VALUES (?)'
                );
                $insertNeighborhood->execute([$neighborhood]);
            }
            $insertItem = $pdo->prepare(
                'INSERT INTO sale_items (sale_id, product_id, brand, model, size, ramoneado, original_size, quantity, unit_cost, unit_price) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
            );
            foreach ($pairs as $pair) {
                $product = $pair['product'];
                $insertItem->execute([
                    $saleId,
                    $product['id'],
                    $product['brand'],
                    $product['model'],
                    $pair['size'],
                    $pair['ramoneado'],
                    $pair['original_size'],
                    $pair['unit_cost'],
                    cents_to_decimal($pair['price_cents']),
                ]);
            }
            if (!$offlineSync) {
                $pdo->commit();
            }
            set_flash(
                'success',
                $action === 'update_sale'
                    ? 'Comanda actualizada. Ganancia neta: ' . format_money($netProfit) . '.'
                    : ($pendingDispatch
                        ? 'Comanda guardada como pendiente. No aparecerá en Comandas hasta despacharla.'
                        : 'Comanda registrada. Total cobrado: ' . format_money($totalCollected) . ' | Ganancia neta: ' . format_money($netProfit) . '.')
            );
        } catch (Throwable $exception) {
            if (!$offlineSync && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    } elseif ($action === 'dispatch_pending_sale') {
        $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
        if ($saleId === false || $saleId < 1) {
            throw new RuntimeException('Selecciona una comanda pendiente válida.');
        }
        if (!$offlineSync) {
            $pdo->beginTransaction();
        }
        try {
            $select = $pdo->prepare(
                "SELECT neighborhood FROM sales WHERE id = ? AND status = 'pending_dispatch' FOR UPDATE"
            );
            $select->execute([$saleId]);
            $neighborhood = $select->fetchColumn();
            if ($neighborhood === false) {
                throw new RuntimeException('La comanda pendiente ya fue despachada o no existe.');
            }
            $update = $pdo->prepare(
                "UPDATE sales SET status = 'sold' WHERE id = ? AND status = 'pending_dispatch'"
            );
            $update->execute([$saleId]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('No se pudo despachar la comanda. Actualiza la página e inténtalo de nuevo.');
            }
            $insertNeighborhood = $pdo->prepare(
                'INSERT IGNORE INTO neighborhood_suggestions (name) VALUES (?)'
            );
            $insertNeighborhood->execute([$neighborhood]);
            if (!$offlineSync) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if (!$offlineSync && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        set_flash('success', 'Comanda despachada y registrada como Vendido.');
    } elseif ($action === 'update_sale_status') {
        $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string) ($_POST['status'] ?? '');
        $statusLabels = [
            'sold' => 'Vendido',
            'cancelled' => 'Cancelado',
            'returned_paid_delivery' => 'Devuelto - pagó domicilio',
            'returned_unpaid_delivery' => 'Devuelto - no pagó domicilio',
        ];
        if ($saleId === false || $saleId < 1 || !isset($statusLabels[$status])) {
            throw new RuntimeException('Selecciona un estado válido para la comanda.');
        }
        $update = $pdo->prepare(
            "UPDATE sales SET status = ? WHERE id = ? AND status <> 'pending_dispatch'"
        );
        $update->execute([$status, $saleId]);
        if ($update->rowCount() === 0) {
            $exists = $pdo->prepare(
                "SELECT id FROM sales WHERE id = ? AND status <> 'pending_dispatch'"
            );
            $exists->execute([$saleId]);
            if (!$exists->fetch()) {
                throw new RuntimeException('La comanda ya no existe.');
            }
        }
        set_flash('success', 'Estado actualizado: ' . $statusLabels[$status] . '.');
    } elseif ($action === 'update_liquidation_status') {
        $saleId = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
        $liquidationStatus = (string) ($_POST['liquidation_status'] ?? '');
        $liquidationLabels = [
            'pending' => 'Pendiente por liquidar',
            'liquidated' => 'Liquidada',
        ];
        if ($saleId === false || $saleId < 1 || !isset($liquidationLabels[$liquidationStatus])) {
            throw new RuntimeException('Selecciona un estado de liquidación válido para la comanda.');
        }
        $update = $pdo->prepare(
            "UPDATE sales SET liquidation_status = ?, liquidated_at = CASE WHEN ? = 'liquidated' THEN NOW() ELSE NULL END
            WHERE id = ? AND status <> 'pending_dispatch'"
        );
        $update->execute([$liquidationStatus, $liquidationStatus, $saleId]);
        if ($update->rowCount() === 0) {
            $exists = $pdo->prepare(
                "SELECT id FROM sales WHERE id = ? AND status <> 'pending_dispatch'"
            );
            $exists->execute([$saleId]);
            if (!$exists->fetch()) {
                throw new RuntimeException('La comanda ya no existe.');
            }
        }
        set_flash('success', 'Estado de liquidación actualizado: ' . $liquidationLabels[$liquidationStatus] . '.');
    } elseif ($action === 'finalize_liquidation') {
        $saleIds = parse_liquidation_sale_ids($_POST['sale_ids'] ?? null);
        if (!$offlineSync) {
            $pdo->beginTransaction();
        }
        try {
            $pendingSales = load_pending_liquidation_sales($pdo, $saleIds, true);
            $summary = calculate_liquidation_summary($pendingSales);
            $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
            $update = $pdo->prepare(
                "UPDATE sales SET liquidation_status = 'liquidated', liquidated_at = NOW()
                WHERE liquidation_status = 'pending' AND id IN (" . $placeholders . ')'
            );
            $update->execute($saleIds);
            if ($update->rowCount() !== $summary['order_count']) {
                throw new RuntimeException('No se pudieron liquidar todas las comandas seleccionadas. Actualiza la página e inténtalo de nuevo.');
            }
            if (!$offlineSync) {
                $pdo->commit();
            }
        } catch (Throwable $exception) {
            if (!$offlineSync && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        set_flash(
            'success',
            'Liquidación registrada con ' . $summary['order_count'] . ' pedidos. Ganancia neta: ' .
                format_liquidation_money($summary['net_profit_cents']) . '.'
        );
    } elseif ($action === 'delete_sale') {
        $saleId = (int) ($_POST['sale_id'] ?? 0);
        $delete = $pdo->prepare('DELETE FROM sales WHERE id = ?');
        $delete->execute([$saleId]);
        if ($delete->rowCount() === 0) {
            throw new RuntimeException('La venta ya no existe.');
        }
        set_flash('success', 'Venta eliminada.');
    } else {
        throw new RuntimeException('La operación solicitada no es válida.');
    }
} catch (Throwable $exception) {
    if ($offlineSync && $pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($offlineSync && $action === 'save_product') {
        remove_photo_files($newPhotos);
    }
    $operationError = $exception;
    set_flash('error', $exception->getMessage());
}

if ($offlineSync) {
    header('Content-Type: application/json; charset=utf-8');
    if ($operationError !== null) {
        $unavailable = $operationError instanceof PDOException ||
            strpos($operationError->getMessage(), 'No se pudo conectar con la base de datos') !== false;
        http_response_code($unavailable ? 503 : 422);
        echo json_encode(['ok' => false, 'message' => $operationError->getMessage()]);
        exit;
    }
    try {
        $receipt = $pdo->prepare(
            'INSERT INTO offline_operation_receipts (operation_id, action) VALUES (?, ?)'
        );
        $receipt->execute([$offlineOperationId, $action]);
        $pdo->commit();
        remove_photo_files($photosToRemove);
        echo json_encode(['ok' => true, 'redirect' => $redirectPage]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        unset($_SESSION['flash']);
        set_flash('error', 'No se pudo confirmar la sincronización. Se intentará de nuevo.');
        http_response_code(503);
        echo json_encode(['ok' => false, 'message' => 'No se pudo confirmar la sincronización. Se intentará de nuevo.']);
    }
    exit;
}

redirect_to($redirectPage);
