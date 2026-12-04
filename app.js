if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('./sw.js?v=11').catch(function (error) {
        console.error('No se pudo registrar el Service Worker:', error);
    });
}

function formatCents(value) {
    var amount = Math.abs(value);
    var dollars = Math.floor(amount / 100);
    var cents = amount % 100;
    var displayAmount = String(dollars);
    if (cents !== 0) {
        displayAmount += '.' + String(cents).padStart(2, '0');
    }
    return (value < 0 ? '-$' : '$') + displayAmount;
}

(function () {
    'use strict';

    var databaseName = 'registro-venta-offline';
    var storeName = 'outbox';
    var databasePromise;
    var syncing = false;
    var notice;

    function openDatabase() {
        if (databasePromise) {
            return databasePromise;
        }
        databasePromise = new Promise(function (resolve, reject) {
            var request = indexedDB.open(databaseName, 1);
            request.onupgradeneeded = function () {
                if (!request.result.objectStoreNames.contains(storeName)) {
                    request.result.createObjectStore(storeName, { keyPath: 'id' });
                }
            };
            request.onsuccess = function () {
                resolve(request.result);
            };
            request.onerror = function () {
                reject(request.error || new Error('No se pudo abrir la bandeja offline.'));
            };
        });
        return databasePromise;
    }

    function readEntries() {
        return openDatabase().then(function (database) {
            return new Promise(function (resolve, reject) {
                var request = database.transaction(storeName, 'readonly').objectStore(storeName).getAll();
                request.onsuccess = function () {
                    resolve(request.result.sort(function (left, right) {
                        return left.createdAt - right.createdAt;
                    }));
                };
                request.onerror = function () {
                    reject(request.error || new Error('No se pudo consultar la bandeja offline.'));
                };
            });
        });
    }

    function saveEntry(entry) {
        return openDatabase().then(function (database) {
            return new Promise(function (resolve, reject) {
                var transaction = database.transaction(storeName, 'readwrite');
                transaction.objectStore(storeName).put(entry);
                transaction.oncomplete = resolve;
                transaction.onerror = function () {
                    reject(transaction.error || new Error('No se pudo guardar la operación pendiente.'));
                };
                transaction.onabort = function () {
                    reject(transaction.error || new Error('No se pudo guardar la operación pendiente.'));
                };
            });
        });
    }

    function removeEntry(id) {
        return openDatabase().then(function (database) {
            return new Promise(function (resolve, reject) {
                var transaction = database.transaction(storeName, 'readwrite');
                transaction.objectStore(storeName).delete(id);
                transaction.oncomplete = resolve;
                transaction.onerror = function () {
                    reject(transaction.error || new Error('No se pudo actualizar la bandeja offline.'));
                };
            });
        });
    }

    function claimNextEntry() {
        return openDatabase().then(function (database) {
            return new Promise(function (resolve, reject) {
                var transaction = database.transaction(storeName, 'readwrite');
                var store = transaction.objectStore(storeName);
                var request = store.getAll();
                var selected = null;
                request.onsuccess = function () {
                    var now = Date.now();
                    selected = request.result
                        .filter(function (entry) {
                            return entry.state === 'queued' ||
                                (entry.state === 'sending' && now - entry.updatedAt > 60000);
                        })
                        .sort(function (left, right) {
                            return left.createdAt - right.createdAt;
                        })[0] || null;
                    if (selected) {
                        selected.state = 'sending';
                        selected.updatedAt = now;
                        store.put(selected);
                    }
                };
                transaction.oncomplete = function () {
                    resolve(selected);
                };
                transaction.onerror = function () {
                    reject(transaction.error || new Error('No se pudo leer la bandeja offline.'));
                };
            });
        });
    }

    function updateStatus(message, failedCount) {
        if (!notice) {
            return;
        }
        notice.replaceChildren();
        if (message) {
            var text = document.createElement('span');
            text.textContent = message;
            notice.appendChild(text);
        }
        if (failedCount > 0) {
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'offline-status-button';
            retry.textContent = 'Actualizar sesión y reintentar';
            retry.addEventListener('click', retryFailedEntries);
            notice.appendChild(retry);
            var discard = document.createElement('button');
            discard.type = 'button';
            discard.className = 'offline-status-button';
            discard.textContent = 'Descartar rechazados';
            discard.addEventListener('click', discardFailedEntries);
            notice.appendChild(discard);
        }
        notice.hidden = !message && failedCount === 0;
    }

    function refreshStatus() {
        return readEntries().then(function (entries) {
            var failed = entries.filter(function (entry) {
                return entry.state === 'failed';
            });
            if (!navigator.onLine) {
                updateStatus(
                    'Sin conexión. ' + entries.length + ' cambio(s) guardado(s) en este dispositivo; se enviarán al servidor cuando vuelva la conexión.',
                    failed.length
                );
            } else if (failed.length) {
                updateStatus(
                    failed.length + ' cambio(s) necesitan atención: ' + (failed[0].error || 'el servidor los rechazó.'),
                    failed.length
                );
            } else if (entries.length) {
                updateStatus(
                    entries.length + ' cambio(s) esperando sincronización. Se mostrarán en las listas cuando el servidor los reciba.',
                    0
                );
            } else {
                updateStatus('', 0);
            }
        }).catch(function (error) {
            console.error('No se pudo consultar la bandeja offline:', error);
            updateStatus('No se pudo leer la bandeja de cambios offline. No cierres esta página e inténtalo de nuevo.', 0);
        });
    }

    function makeOperationId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        var hex = Array.prototype.map.call(bytes, function (byte) {
            return byte.toString(16).padStart(2, '0');
        }).join('');
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) +
            '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }

    function serializeForm(formData) {
        var fields = [];
        formData.forEach(function (value, name) {
            if (value instanceof File) {
                if (value.name !== '' || value.size > 0) {
                    fields.push({ name: name, value: value, filename: value.name });
                }
            } else {
                fields.push({ name: name, value: value });
            }
        });
        return fields;
    }

    function buildFormData(fields) {
        var formData = new FormData();
        fields.forEach(function (field) {
            if (field.filename) {
                formData.append(field.name, field.value, field.filename);
            } else {
                formData.append(field.name, field.value);
            }
        });
        return formData;
    }

    function getFormActionUrl(form) {
        return new URL(form.getAttribute('action') || window.location.href, window.location.href);
    }

    function redirectForForm(formData, form) {
        var action = formData.get('action');
        var page = 'index.php';
        if (action === 'save_product' || action === 'delete_product' || action === 'delete_photo') {
            page = 'catalogo.php';
        } else if (action === 'finalize_liquidation') {
            page = 'calculo_liquidacion.php';
        } else if (action === 'create_pending_sale' || action === 'dispatch_pending_sale') {
            page = 'pendiente.php';
        } else if (action === 'update_sale') {
            var returnPage = formData.get('return_page');
            page = ['comandas.php', 'liquidado.php', 'pendiente.php'].indexOf(returnPage) !== -1
                ? returnPage
                : 'comandas.php';
        } else if (action === 'update_liquidation_status' && formData.get('return_page') === 'liquidado.php') {
            page = 'liquidado.php';
        } else if (action === 'create_sale') {
            page = 'crear_comanda.php';
        } else if (action === 'update_sale_status' ||
            action === 'update_liquidation_status' || action === 'delete_sale') {
            page = 'comandas.php';
        }
        return new URL(page, getFormActionUrl(form)).href;
    }

    function registerBackgroundSync() {
        if (!('serviceWorker' in navigator)) {
            return Promise.resolve();
        }
        return navigator.serviceWorker.ready.then(function (registration) {
            if (registration.sync) {
                return registration.sync.register('registro-venta-offline-actions');
            }
            return undefined;
        }).catch(function (error) {
            console.warn('La sincronización en segundo plano no está disponible:', error);
        });
    }

    function showOperationError(message) {
        updateStatus(message, 0);
        if (notice) {
            notice.hidden = false;
        }
    }

    function handleActionFormSubmit(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') {
            return;
        }
        var actionUrl = getFormActionUrl(form);
        if (actionUrl.origin !== window.location.origin || !actionUrl.pathname.endsWith('/actions.php')) {
            return;
        }
        event.preventDefault();
        var button = form.querySelector('[type="submit"]');
        if (button) {
            button.disabled = true;
        }
        var formData = new FormData(form);
        var operationId = makeOperationId();
        var entry = {
            id: operationId,
            url: actionUrl.href,
            redirect: redirectForForm(formData, form),
            fields: serializeForm(formData),
            state: 'sending',
            createdAt: Date.now(),
            updatedAt: Date.now(),
            error: ''
        };
        var serverAccepted = false;
        saveEntry(entry).then(function () {
            return fetch(actionUrl.href, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'X-Offline-Operation-ID': operationId }
            });
        }).then(function (response) {
            return response.json().then(function (result) {
                if (response.ok && result.ok) {
                    serverAccepted = true;
                    return removeEntry(operationId).then(function () {
                        window.location.assign(new URL(result.redirect, actionUrl.href).href);
                    });
                }
                entry.state = response.status >= 500 ? 'queued' : 'failed';
                entry.error = result.message || 'El servidor no pudo guardar esta operación.';
                entry.updatedAt = Date.now();
                return saveEntry(entry).then(function () {
                    if (entry.state === 'queued') {
                        return registerBackgroundSync().then(function () {
                            sessionStorage.setItem('offline-operation-notice', 'El servidor no está disponible; el cambio quedó guardado y se intentará enviar de nuevo.');
                            window.location.assign(entry.redirect);
                        });
                    }
                    showOperationError(entry.error);
                    if (button) {
                        button.disabled = false;
                    }
                    refreshStatus();
                });
            });
        }).catch(function (error) {
            if (serverAccepted) {
                entry.state = 'queued';
                entry.updatedAt = Date.now();
                return saveEntry(entry).then(registerBackgroundSync).then(function () {
                    sessionStorage.setItem('offline-operation-notice', 'El cambio fue recibido por el servidor; se confirmará automáticamente si hace falta.');
                    window.location.assign(entry.redirect);
                });
            }
            if (error instanceof TypeError || !navigator.onLine) {
                entry.state = 'queued';
                entry.updatedAt = Date.now();
                return saveEntry(entry).then(registerBackgroundSync).then(function () {
                    sessionStorage.setItem('offline-operation-notice', 'El cambio quedó guardado en este dispositivo y se enviará al recuperar la conexión.');
                    window.location.assign(entry.redirect);
                });
            }
            entry.state = 'failed';
            entry.error = error.message || 'No se pudo guardar el cambio.';
            entry.updatedAt = Date.now();
            return saveEntry(entry).then(function () {
                showOperationError(entry.error);
                if (button) {
                    button.disabled = false;
                }
                refreshStatus();
            });
        }).catch(function (error) {
            console.error('No se pudo guardar o enviar la operación:', error);
            if (button) {
                button.disabled = false;
            }
            showOperationError('No se pudo guardar el cambio offline: ' + error.message);
        });
    }

    function sendEntry(entry) {
        return fetch(entry.url, {
            method: 'POST',
            body: buildFormData(entry.fields),
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Offline-Operation-ID': entry.id }
        }).then(function (response) {
            return response.json().then(function (result) {
                if (response.ok && result.ok) {
                    return removeEntry(entry.id).then(function () {
                        return { sent: true };
                    });
                }
                entry.state = response.status >= 500 ? 'queued' : 'failed';
                entry.error = result.message || 'El servidor no pudo guardar esta operación.';
                entry.updatedAt = Date.now();
                return saveEntry(entry).then(function () {
                    return { sent: false, retry: response.status >= 500, error: entry.error };
                });
            });
        }).catch(function (error) {
            entry.state = 'queued';
            entry.updatedAt = Date.now();
            return saveEntry(entry).then(function () {
                return { sent: false, retry: true, error: error.message };
            });
        });
    }

    function synchronizeQueue() {
        if (syncing || !navigator.onLine) {
            return Promise.resolve();
        }
        syncing = true;
        var sentCount = 0;
        function sendNext() {
            return claimNextEntry().then(function (entry) {
                if (!entry) {
                    return;
                }
                return sendEntry(entry).then(function (result) {
                    if (result.sent) {
                        sentCount++;
                        return sendNext();
                    }
                    if (result.retry) {
                        return registerBackgroundSync();
                    }
                });
            });
        }
        return sendNext().then(function () {
            syncing = false;
            if (sentCount > 0) {
                sessionStorage.setItem('offline-sync-complete', String(sentCount));
                window.location.reload();
                return;
            }
            return refreshStatus();
        }).catch(function (error) {
            syncing = false;
            console.error('No se pudieron sincronizar los cambios offline:', error);
            return refreshStatus();
        });
    }

    function retryFailedEntries() {
        readEntries().then(function (entries) {
            var csrfInput = document.querySelector('[name="csrf_token"]');
            var retryable = entries.filter(function (entry) {
                return entry.state === 'failed' &&
                    String(entry.error || '').toLowerCase().indexOf('sesión del formulario venció') !== -1;
            });
            if (!csrfInput || !retryable.length) {
                showOperationError(
                    'El servidor rechazó estos datos. Descarta los cambios rechazados y vuelve a realizar esas acciones con conexión.'
                );
                return;
            }
            return Promise.all(retryable.map(function (entry) {
                entry.fields.forEach(function (field) {
                    if (field.name === 'csrf_token') {
                        field.value = csrfInput.value;
                    }
                });
                entry.state = 'queued';
                entry.error = '';
                entry.updatedAt = Date.now();
                return saveEntry(entry);
            }));
        }).then(synchronizeQueue).catch(function (error) {
            console.error('No se pudieron reintentar los cambios:', error);
            showOperationError('No se pudieron reintentar los cambios: ' + error.message);
        });
    }

    function discardFailedEntries() {
        readEntries().then(function (entries) {
            var failed = entries.filter(function (entry) {
                return entry.state === 'failed';
            });
            if (!failed.length || !window.confirm('¿Descartar ' + failed.length + ' operación(es) rechazadas?')) {
                return;
            }
            return Promise.all(failed.map(function (entry) {
                return removeEntry(entry.id);
            })).then(refreshStatus);
        }).catch(function (error) {
            console.error('No se pudieron descartar los cambios rechazados:', error);
            showOperationError('No se pudieron descartar los cambios rechazados: ' + error.message);
        });
    }

    function toCents(value) {
        var amount = Number(value);
        return Number.isFinite(amount) ? Math.round(amount * 100) : 0;
    }

    function appendCell(row, value, heading) {
        var cell = document.createElement(heading ? 'th' : 'td');
        cell.textContent = value;
        row.appendChild(cell);
        return cell;
    }

    function showLiquidationPreview(form, sales) {
        var summary = {
            pairs: 0,
            collected: 0,
            sales: 0,
            losses: 0,
            profit: 0
        };
        sales.forEach(function (sale) {
            if (sale.status === 'sold') {
                summary.collected += toCents(sale.total_collected);
                summary.sales += toCents(sale.total);
                summary.profit += toCents(sale.net_profit);
                sale.items_summary.forEach(function (item) {
                    summary.pairs += Number(item.quantity) || 0;
                });
            } else if (sale.status === 'returned_unpaid_delivery') {
                var loss = toCents(sale.delivery_cost);
                summary.losses += loss;
                summary.profit -= loss;
            }
        });

        var backdrop = document.createElement('div');
        backdrop.className = 'liquidation-modal-backdrop';
        var modal = document.createElement('section');
        modal.className = 'liquidation-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'offline-liquidation-title');
        backdrop.appendChild(modal);

        var heading = document.createElement('div');
        heading.className = 'section-heading';
        var titleGroup = document.createElement('div');
        var eyebrow = document.createElement('p');
        eyebrow.className = 'eyebrow';
        eyebrow.textContent = navigator.onLine ? 'RESUMEN' : 'RESUMEN SIN CONEXIÓN';
        var title = document.createElement('h2');
        title.id = 'offline-liquidation-title';
        title.textContent = 'Cálculo de liquidación';
        titleGroup.appendChild(eyebrow);
        titleGroup.appendChild(title);
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'text-link';
        close.textContent = 'Cerrar';
        close.addEventListener('click', function () {
            backdrop.remove();
        });
        heading.appendChild(titleGroup);
        heading.appendChild(close);
        modal.appendChild(heading);

        var tableWrap = document.createElement('div');
        tableWrap.className = 'table-wrap';
        var table = document.createElement('table');
        table.className = 'invoice-table liquidation-preview-table';
        var tableHead = document.createElement('thead');
        var headerRow = document.createElement('tr');
        ['Pedido', 'Foto', 'Celular', 'Zapatos y cantidad', 'Ramoneado',
            'Lo cobrado, incluido domicilio', 'Venta sin domicilio',
            'Pérdida por devolución sin pago'].forEach(function (label) {
            appendCell(headerRow, label, true);
        });
        tableHead.appendChild(headerRow);
        table.appendChild(tableHead);
        var tableBody = document.createElement('tbody');
        sales.forEach(function (sale) {
            var row = document.createElement('tr');
            appendCell(row, 'Comanda #' + sale.id, false);
            var thumbnailsCell = document.createElement('td');
            thumbnailsCell.className = 'thumbnail-cell';
            if (sale.items_summary.length) {
                var thumbnails = document.createElement('div');
                thumbnails.className = 'order-thumbnails';
                sale.items_summary.forEach(function (item) {
                    if (item.photo_path) {
                        var image = document.createElement('img');
                        image.className = 'product-thumbnail';
                        image.src = item.photo_path;
                        image.alt = item.name;
                        thumbnails.appendChild(image);
                    } else {
                        var placeholder = document.createElement('span');
                        placeholder.className = 'product-thumbnail-placeholder';
                        placeholder.textContent = '—';
                        thumbnails.appendChild(placeholder);
                    }
                });
                thumbnailsCell.appendChild(thumbnails);
            } else {
                thumbnailsCell.textContent = '—';
            }
            row.appendChild(thumbnailsCell);
            appendCell(row, sale.buyer_phone || '—', false);
            var itemsCell = document.createElement('td');
            sale.items_summary.forEach(function (item) {
                var itemLine = document.createElement('span');
                itemLine.className = 'offline-liquidation-item';
                itemLine.textContent = item.name + ' × ' + item.quantity;
                itemsCell.appendChild(itemLine);
            });
            if (!sale.items_summary.length) {
                itemsCell.textContent = '—';
            }
            row.appendChild(itemsCell);
            var ramoneadoCell = document.createElement('td');
            var ramoneadoItems = sale.ramoneado_summary || [];
            if (ramoneadoItems.length) {
                ramoneadoItems.forEach(function (item) {
                    var ramoneadoLine = document.createElement('span');
                    ramoneadoLine.className = 'offline-liquidation-item';
                    ramoneadoLine.textContent = item.name + ' × ' + item.quantity +
                        ' · Talla original: ' + (item.original_size || 'No registrada') +
                        ' (vendida ' + item.size + ')';
                    ramoneadoCell.appendChild(ramoneadoLine);
                });
            } else {
                ramoneadoCell.textContent = '—';
            }
            row.appendChild(ramoneadoCell);
            appendCell(row, formatCents(sale.status === 'sold' ? toCents(sale.total_collected) : 0), false);
            appendCell(row, formatCents(sale.status === 'sold' ? toCents(sale.total) : 0), false);
            appendCell(row, formatCents(sale.status === 'returned_unpaid_delivery' ? -toCents(sale.delivery_cost) : 0), false);
            tableBody.appendChild(row);
        });
        table.appendChild(tableBody);
        tableWrap.appendChild(table);
        modal.appendChild(tableWrap);

        var totals = document.createElement('div');
        totals.className = 'liquidation-preview-totals';
        [
            ['Pedidos seleccionados', String(sales.length)],
            ['Pares vendidos', String(summary.pairs)],
            ['Total cobrado', formatCents(summary.collected)],
            ['Ventas sin domicilio', formatCents(summary.sales)],
            ['Pérdidas por devoluciones', formatCents(-summary.losses)]
        ].forEach(function (item) {
            var line = document.createElement('div');
            var label = document.createElement('span');
            label.textContent = item[0];
            var value = document.createElement('strong');
            value.textContent = item[1];
            line.appendChild(label);
            line.appendChild(value);
            totals.appendChild(line);
        });
        var net = document.createElement('div');
        net.className = 'liquidation-net-total';
        var netLabel = document.createElement('span');
        netLabel.textContent = 'Ganancia neta de esta liquidación';
        var netValue = document.createElement('strong');
        netValue.textContent = formatCents(summary.profit);
        net.appendChild(netLabel);
        net.appendChild(netValue);
        totals.appendChild(net);
        modal.appendChild(totals);

        var confirmForm = document.createElement('form');
        confirmForm.action = new URL('actions.php', getFormActionUrl(form)).href;
        confirmForm.method = 'post';
        confirmForm.className = 'liquidation-confirm-form';
        [
            ['csrf_token', form.querySelector('[name="csrf_token"]').value],
            ['action', 'finalize_liquidation']
        ].forEach(function (field) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = field[0];
            input.value = field[1];
            confirmForm.appendChild(input);
        });
        sales.forEach(function (sale) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'sale_ids[]';
            input.value = sale.id;
            confirmForm.appendChild(input);
        });
        var finalize = document.createElement('button');
        finalize.className = 'button button-primary';
        finalize.type = 'submit';
        finalize.textContent = 'Aceptar y liquidar';
        var cancel = document.createElement('button');
        cancel.className = 'button button-outline';
        cancel.type = 'button';
        cancel.textContent = 'Cancelar';
        cancel.addEventListener('click', function () {
            backdrop.remove();
        });
        confirmForm.appendChild(finalize);
        confirmForm.appendChild(cancel);
        modal.appendChild(confirmForm);
        document.body.appendChild(backdrop);
    }

    function handleLiquidationPreviewSubmit(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) ||
            !form.classList.contains('liquidation-selection-form')) {
            return;
        }
        event.preventDefault();
        var selected = Array.prototype.slice.call(
            form.querySelectorAll('.sale-checkbox:checked')
        ).map(function (checkbox) {
            return JSON.parse(checkbox.dataset.offlineSale);
        });
        if (!selected.length || selected.length > 1000) {
            showOperationError('Selecciona entre 1 y 1000 comandas para calcular.');
            return;
        }
        showLiquidationPreview(form, selected);
    }

    function initialize() {
        notice = document.getElementById('offline-status');
        if (!notice) {
            return;
        }
        var offlineNotice = sessionStorage.getItem('offline-operation-notice');
        if (offlineNotice) {
            sessionStorage.removeItem('offline-operation-notice');
            updateStatus(offlineNotice, 0);
        }
        var completedCount = sessionStorage.getItem('offline-sync-complete');
        if (completedCount) {
            sessionStorage.removeItem('offline-sync-complete');
            updateStatus('Se sincronizaron ' + completedCount + ' cambio(s). La página se actualizó con los datos del servidor.', 0);
        }
        document.addEventListener('submit', handleLiquidationPreviewSubmit);
        document.addEventListener('submit', handleActionFormSubmit);
        window.addEventListener('online', synchronizeQueue);
        window.addEventListener('offline', refreshStatus);
        if (navigator.serviceWorker) {
            navigator.serviceWorker.addEventListener('message', function (event) {
                if (event.data && event.data.type === 'offline-sync-updated') {
                    synchronizeQueue();
                }
            });
        }
        refreshStatus();
        if (navigator.onLine) {
            synchronizeQueue();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize);
    } else {
        initialize();
    }
}());

document.addEventListener('DOMContentLoaded', function () {
    document.addEventListener('focusin', function (event) {
        var input = event.target;
        if (input.matches('[data-clear-zero]') && input.value !== '' && Number(input.value) === 0) {
            input.dataset.clearedZero = 'true';
            input.value = '';
        }
    });
    document.addEventListener('focusout', function (event) {
        var input = event.target;
        if (input.matches('[data-clear-zero]') && input.dataset.clearedZero === 'true') {
            if (input.value === '') {
                input.value = '0';
            }
            delete input.dataset.clearedZero;
        }
    });

    var saleFilterBy = document.getElementById('sale-filter-by');
    var saleFilterValue = document.getElementById('sale-filter-value');
    if (saleFilterBy && saleFilterValue) {
        var filterPlaceholders = {
            buyer_name: 'Escribe el nombre o parte del nombre',
            date: '',
            number: 'Escribe el número de comanda',
            status: 'Elige o escribe un estado',
            neighborhood: 'Escribe el barrio o parte del barrio',
            phone: 'Escribe el celular completo o una parte'
        };
        function updateSaleFilterPlaceholder() {
            var isDateFilter = saleFilterBy.value === 'date';
            saleFilterValue.type = isDateFilter ? 'date' : 'text';
            if (isDateFilter) {
                saleFilterValue.removeAttribute('list');
            } else {
                saleFilterValue.setAttribute('list', 'sale-filter-statuses');
            }
            saleFilterValue.placeholder = filterPlaceholders[saleFilterBy.value] || 'Elige un criterio primero';
        }
        saleFilterBy.addEventListener('change', updateSaleFilterPlaceholder);
        updateSaleFilterPlaceholder();
    }

    var pairCount = document.getElementById('pair-count');
    var pairLines = document.getElementById('pair-lines');
    var pairTemplate = document.getElementById('pair-template');
    var initialPairsElement = document.getElementById('initial-pairs');
    var deliveryFee = document.getElementById('delivery-fee');
    var subtotalOutput = document.getElementById('sale-subtotal');
    var totalCollected = document.getElementById('total-collected');
    var resetTotal = document.getElementById('reset-total');

    if (!pairCount || !pairLines || !pairTemplate || !deliveryFee || !subtotalOutput || !totalCollected) {
        return;
    }

    function updatePairNames() {
        pairLines.querySelectorAll('.pair-line').forEach(function (row, index) {
            row.dataset.pairIndex = String(index);
            row.querySelector('.pair-heading strong').textContent = 'Par ' + (index + 1);
            row.querySelectorAll('.sold-size').forEach(function (input) {
                input.name = 'pair_size[' + index + ']';
            });
            row.querySelectorAll('.original-size').forEach(function (input) {
                input.name = 'pair_original_size[' + index + ']';
            });
        });
    }

    function updatePairProductImage(row) {
        var product = row.querySelector('.pair-product');
        var option = product.options[product.selectedIndex];
        var imageBox = row.querySelector('.pair-product-image');
        var image = row.querySelector('.pair-product-thumbnail');
        var placeholder = row.querySelector('.pair-product-image-placeholder');
        var photoPath = option && product.value ? (option.dataset.photo || '') : '';

        imageBox.hidden = !product.value;
        image.hidden = !photoPath;
        placeholder.hidden = !product.value || Boolean(photoPath);
        if (photoPath) {
            image.src = photoPath;
            image.alt = option.textContent.trim();
        } else {
            image.removeAttribute('src');
            image.alt = '';
        }
    }

    function updatePairSizes(row) {
        updatePairProductImage(row);
        var product = row.querySelector('.pair-product');
        var selectedOption = product.options[product.selectedIndex];
        var availableSizes = selectedOption && selectedOption.value
            ? (selectedOption.dataset.sizes || '').split(',').filter(Boolean)
            : [];
        var historicalProduct = row.dataset.originalSaleProductId === product.value;
        var soldSize = row.querySelector('.sold-size:checked');
        var ramoneado = row.querySelector('.pair-ramoneado').value === '1';
        var originalSizeField = row.querySelector('.original-size-field');
        var originalSizeInputs = row.querySelectorAll('.original-size');
        var summary = row.querySelector('.ramoneado-summary');

        row.querySelectorAll('.sold-size').forEach(function (input) {
            var available = availableSizes.indexOf(input.value) !== -1 ||
                (historicalProduct && row.dataset.originalSaleSize === input.value);
            var label = input.closest('.size-option');
            label.classList.toggle('available', available);
            label.classList.toggle('unavailable', !available);
            input.disabled = !available;
            if (!available && input.checked) {
                input.checked = false;
            }
        });
        soldSize = row.querySelector('.sold-size:checked');
        originalSizeField.hidden = !ramoneado;
        originalSizeInputs.forEach(function (input) {
            var available = availableSizes.indexOf(input.value) !== -1;
            var historicalOriginalSize = historicalProduct &&
                row.dataset.originalSaleOriginalSize === input.value;
            var sameAsSold = soldSize && soldSize.value === input.value;
            var selectable = ramoneado && (!available || historicalOriginalSize) &&
                !sameAsSold && Boolean(product.value);
            var label = input.closest('.size-option');
            label.classList.toggle('available', available);
            label.classList.toggle('unavailable', !available);
            input.disabled = !selectable;
            input.required = ramoneado;
            if (!selectable && input.checked) {
                input.checked = false;
            }
        });
        var chosenOriginalSize = row.querySelector('.original-size:checked');
        summary.hidden = !ramoneado || !chosenOriginalSize;
        summary.textContent = chosenOriginalSize
            ? 'Ramoneado: Sí - Talla original: ' + chosenOriginalSize.value
            : '';
    }

    function recalculateTotal() {
        var subtotalCents = 0;
        pairLines.querySelectorAll('.pair-line').forEach(function (row) {
            var priceInput = row.querySelector('.pair-price');
            var amount = priceInput ? Number(priceInput.value || 0) : 0;
            subtotalCents += Math.round(amount * 100);
        });

        var feeCents = Math.round(Number(deliveryFee.value || 0) * 100);
        subtotalOutput.textContent = formatCents(subtotalCents);
        if (totalCollected.dataset.manual !== 'true') {
            totalCollected.value = String((subtotalCents + feeCents) / 100);
        }
    }

    function resizePairRows() {
        var count = Math.max(1, Math.min(30, parseInt(pairCount.value, 10) || 1));
        pairCount.value = String(count);
        while (pairLines.querySelectorAll('.pair-line').length < count) {
            var index = pairLines.querySelectorAll('.pair-line').length;
            var html = pairTemplate.innerHTML
                .replace(/__INDEX__/g, String(index))
                .replace(/__NUMBER__/g, String(index + 1));
            var wrapper = document.createElement('div');
            wrapper.innerHTML = html.trim();
            pairLines.appendChild(wrapper.firstElementChild);
        }
        while (pairLines.querySelectorAll('.pair-line').length > count) {
            pairLines.lastElementChild.remove();
        }
        updatePairNames();
        pairLines.querySelectorAll('.pair-line').forEach(updatePairSizes);
        recalculateTotal();
    }

    pairCount.addEventListener('change', resizePairRows);
    pairLines.addEventListener('change', function (event) {
        if (event.target.matches('.pair-product')) {
            var row = event.target.closest('.pair-line');
            var option = event.target.options[event.target.selectedIndex];
            var priceInput = row ? row.querySelector('.pair-price') : null;
            if (priceInput) {
                priceInput.value = option && option.value
                    ? String(Number(option.dataset.price || 0))
                    : '';
            }
            if (row) {
                updatePairSizes(row);
            }
        } else if (event.target.matches('.pair-ramoneado, .sold-size, .original-size')) {
            updatePairSizes(event.target.closest('.pair-line'));
        }
        recalculateTotal();
    });
    pairLines.addEventListener('input', function (event) {
        if (event.target.matches('.pair-price')) {
            recalculateTotal();
        }
    });
    deliveryFee.addEventListener('input', recalculateTotal);
    totalCollected.addEventListener('input', function () {
        totalCollected.dataset.manual = 'true';
    });
    if (resetTotal) {
        resetTotal.addEventListener('click', function () {
            totalCollected.dataset.manual = 'false';
            recalculateTotal();
        });
    }

    resizePairRows();
    if (initialPairsElement) {
        var initialPairs = JSON.parse(initialPairsElement.textContent);
        initialPairs.forEach(function (pair, index) {
            var row = pairLines.querySelectorAll('.pair-line')[index];
            var product = row.querySelector('.pair-product');
            if (pair.product_id === 'legacy') {
                var legacyOption = document.createElement('option');
                legacyOption.value = 'legacy';
                legacyOption.textContent = [pair.brand, pair.model].filter(Boolean).join(' ') +
                    ' · conservar modelo eliminado';
                legacyOption.dataset.sizes = '';
                product.appendChild(legacyOption);
            }
            row.dataset.originalSaleProductId = pair.product_id;
            row.dataset.originalSaleSize = pair.size;
            row.dataset.originalSaleOriginalSize = pair.original_size;
            product.value = pair.product_id;
            row.querySelector('.pair-price').value = pair.price;
            row.querySelector('.pair-ramoneado').value = pair.ramoneado;
            updatePairSizes(row);
            var soldSize = row.querySelector('.sold-size[value="' + pair.size + '"]');
            if (soldSize) {
                soldSize.checked = true;
            }
            updatePairSizes(row);
            if (pair.original_size) {
                var originalSize = row.querySelector('.original-size[value="' + pair.original_size + '"]');
                if (originalSize) {
                    originalSize.checked = true;
                }
            }
            updatePairSizes(row);
        });
        totalCollected.dataset.manual = 'true';
        recalculateTotal();
    }
});
