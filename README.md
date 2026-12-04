# Registro de ventas de zapatos

Aplicación personal en PHP y MySQL/MariaDB para administrar modelos, fotos, comandas y ganancias.

## Iniciar en XAMPP

1. Inicia **Apache** y **MySQL** desde el panel de XAMPP.
2. Para una instalación nueva, abre phpMyAdmin e importa `schema.sql`. Ese archivo crea la base `registro_ventas_zapatos` y todas las tablas que necesita la aplicación.
3. Si ya tienes una base de datos con información, no la reemplaces con un esquema de instalación; respáldala antes de cualquier cambio. `schema.sql` es para instalaciones nuevas. La aplicación crea automáticamente la tabla de tallas y agrega la columna de talla original al entrar al catálogo o a las comandas. Los modelos existentes empiezan sin tallas marcadas; edítalos para configurar su disponibilidad.
4. Abre `http://localhost/RegistroVenta/`. El navbar separa **Inicio**, **Catálogo**, **Crear comanda**, **Pendiente**, **Comandas**, **Cálculo liquidación** y **Liquidado**.

La conexión predeterminada usa `127.0.0.1`, base de datos `registro_ventas_zapatos`, usuario `root` y contraseña vacía, como en una instalación típica de XAMPP. Si tu instalación tiene otros datos, configura `DB_HOST`, `DB_NAME`, `DB_USER` y `DB_PASSWORD` para Apache/PHP.

## Uso como aplicación web progresiva (PWA)

La aplicación incluye un manifest y un Service Worker. Para instalarla en un servidor, debe servirse por HTTPS; `http://localhost` también se considera un origen seguro para desarrollo. En Android, usa la opción de instalar aplicación del navegador. En iOS, abre el sitio en Safari y elige **Compartir > Añadir a pantalla de inicio**.

Los íconos de instalación están en `icons/icon-180.png`, `icons/icon-192.png` y `icons/icon-512.png`. El Service Worker guarda los recursos estáticos y la página de inicio; las demás páginas e imágenes quedan disponibles offline después de visitarlas con conexión. Los formularios de catálogo, comandas, estados y liquidaciones se guardan en una bandeja local de IndexedDB cuando el servidor no responde y se envían al recuperar la conexión. La vista previa de liquidación también puede calcularse con las comandas cargadas previamente. Los cambios pendientes se muestran en la página, pero las listas y totales solo reflejan el estado confirmado por el servidor después de sincronizar. Mantén abierta la aplicación o vuelve a abrirla al recuperar conexión: la sincronización en segundo plano depende del navegador y no está disponible en todos, especialmente Safari/iOS.

Los reintentos usan identificadores únicos para impedir que una comanda se registre dos veces si se pierde la respuesta del servidor. `schema.sql` crea la tabla de confirmaciones en instalaciones nuevas; en bases existentes, `actions.php` la crea automáticamente al recibir la primera operación sincronizada.

La migración consolida registros del mismo modelo y marca, mueve sus fotos e historial de ventas al registro conservado y elimina los antiguos campos de talla y stock del catálogo. La disponibilidad actual se administra por modelo mediante la tabla `product_sizes`. Si había registros duplicados con precios o costos distintos, conserva los precios del registro con el ID más antiguo; revisa esos casos antes de migrar.

## Uso

- Registra cada modelo una sola vez con marca, fotos, costo de compra por par y precio de venta por par. Marca también las tallas disponibles del 33 al 44; puedes editarlas desde el catálogo. Las tallas disponibles se muestran en verde y las demás en gris.
- Para una comanda, indica cuántos pares incluye. Cada par permite elegir su modelo y una talla vendida marcada como disponible. Si eliges “Ramoneado: Sí”, selecciona además la talla original solicitada entre las tallas no disponibles; ambas tallas quedan guardadas en la comanda.
- En **Pendiente**, registra con el mismo formulario las comandas que aún no se pueden despachar. Solo aparecen en esa página y pasan a **Comandas** con estado **Vendido** al pulsar **DESPACHADO**.
- Desde **Comandas**, **Liquidado** o **Pendiente**, puedes editar los datos del comprador, domicilio, pares, precios y cobros. Las comandas liquidadas conservan su liquidación; sus ganancias y estadísticas se recalculan con los datos editados. El nombre del comprador puede ser de una sola palabra.
- Completa nombre y celular del comprador, además del domicilio cobrado, el costo real del domicilio, dirección y barrio. El total se calcula con los modelos y el domicilio; puedes editar el total cobrado.
- En **Comandas**, se muestran hasta las 1000 comandas más recientes, agrupadas por fecha de creación. Puedes filtrar por nombre del comprador, fecha, número de comanda, estado, barrio o celular; se aplica un criterio a la vez.
- Cada comanda nueva inicia con estado de liquidación **Pendiente por liquidar**. Puedes cambiarlo a **Liquidada** desde **Comandas**; las liquidadas aparecen también en **Liquidado** y permanecen en **Comandas**.
- En **Cálculo liquidación**, selecciona hasta 1000 comandas pendientes para previsualizar lo cobrado, las ventas sin domicilio, las pérdidas por devoluciones y la ganancia neta. Al aceptar, quedan liquidadas y se registran con la fecha del cálculo.
- En **Liquidado**, las comandas se agrupan por fecha de liquidación; cada grupo muestra pedidos, pares vendidos, recaudado y ganancia neta, junto con el resultado neto acumulado y las pérdidas por devoluciones.
- Cada comanda muestra el resumen en columnas de cantidad, modelo y precio, junto con la talla vendida, Ramoneado y la talla original solicitada cuando corresponde, domicilio y totales.
- La ganancia neta se calcula como total cobrado menos el costo de compra de cada par y el costo real del domicilio. “Ramoneado” solo se guarda como recordatorio y no afecta el cálculo.
- Cada comanda puede marcarse como **Vendido**, **Cancelado**, **Devuelto - pagó domicilio** o **Devuelto - no pagó domicilio**. Solo las vendidas cuentan como ingresos y pares vendidos; canceladas y devueltas con domicilio pagado suman $0 de ganancia. Una devolución sin domicilio pagado resta el costo real del domicilio como pérdida.
- Las fotos se guardan en `uploads/`. Se aceptan JPG, PNG, WEBP y GIF, hasta 5 MB por foto y 8 fotos por carga.

Para respaldar la aplicación, conserva tanto la base de datos como la carpeta `uploads/`. Si XAMPP rechaza fotos grandes, revisa `upload_max_filesize` y `post_max_size` en `php.ini`.
