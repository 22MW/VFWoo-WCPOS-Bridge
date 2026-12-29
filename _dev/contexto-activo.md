# Contexto activo

> **ANTES DE TOCAR CUALQUIER PANTALLA DEL POS: leer `_dev/estilos-pos.md` y `_dev/CLAUDE.md`.** Se reutiliza siempre el sistema de diseño de Webkul (clases, **ids**, variables) copiando su pantalla modelo, sin preguntar; cero CSS de aspecto; si hace falta algo nuevo, avisar, crearlo una vez en `core.js` (`ui`) y reutilizarlo; comprobar con números contra el modelo.

## Plugin objetivo

`vfwoo-webkul-pos-bridge` (última release estable **2.1.0**, rama `dev-vfwoo-webkul-pos-bridge`, desarrollo en `2.1.0.11`, Woo Point of Sale **7.4.1** de Webkul)

## Instrucciones vigentes

- **Estilos:** primero los del POS (variables `--primary`, `--secondary`, `--text-color`, `--primary-accent`… y clases como `primary`), y siempre en tema claro y oscuro. Ver D-020.
- **Orden de `_dev/`:** solo memoria, scripts y lo que usamos; planes, ideas e investigaciones en `_dev/temp/`. Ver D-021.
- **Preguntas y comprobaciones:** cuando el usuario pregunta, pide «mira si se puede» o «comprueba», se **investiga y se entrega un plan**; no se aplica ningún cambio hasta que diga «hazlo» (o equivalente). Regla de la sesión del 2026-09-20.
- **Release:** con `_dev/deploy-release.sh` (primero `--dry-run`); token en `_dev/.env`; el actualizador no se activa en copias con `.git`. Ver `proceso-release.md` y D-019. El script exige el árbol limpio: los documentos internos sin versionar (`_dev/comercial/`, costes, landing de Rafa, respuesta a Webkul) están excluidos en local con `.git/info/exclude` (el repo es **público**: nunca subirlos).
- **Probar en local por HTTPS:** `https://pos.local/pos` (por `http` el navegador no permite service workers). La caja guarda el JS/CSS en caché: tras un cambio, recargar con Ctrl+F5.
- **Traducción de Webkul:** `_dev/traducciones/` (README allí). El `.po` es la fuente; el `.json` se regenera con `po2json.py`. **No va en el ZIP**: copiar a mano `wc_pos-es_ES.mo` y el `.json` con hash a `wp-content/languages/plugins/` de cada sitio.

## Hecho (2026-12-29)

- **Dev 2.1.0.8, sin publicar: admin por secciones con el 22MW Admin Kit 2.6.1** (D-043; `class-admin.php`, `class-admin-status.php`, `22mw-admin-kit/`). Funciones y Ajustes, solo para administradores. Probada en staging con administrador y gestor.
- **Dev 2.1.0.9, sin publicar: Ajustes y Funciones con el kit**, guardados sin recargar (D-043; `class-admin-settings.php`, `class-module-registry.php`). Lo apagado por falta de requisito conserva lo elegido. Probada en staging.
- **Dev 2.1.0.10, sin publicar: Cajeros y Ofertas con el kit** (D-043; `class-cashiers.php`, `class-offers-admin.php`, `assets/js/offers-admin.js`). Solo cambia lo que se pinta y, en Ofertas, encender, borrar y buscar. Probada en staging con cajero, gestor y administrador.
- **Comprobación final del admin (K4), hecha en staging:** los siete criterios bien, salvo las ayudas «?» a 390 px, que se salen de la pantalla (fallo del kit, se arregla en su repositorio).
- **Dev 2.1.0.11, sin publicar: arreglos de esa comprobación** (doble clic al guardar, `assets/js/admin-forms.js`; separación, anchos y textos). **Siguiente:** decidir con el usuario la versión del kit que se publica.
- Visto y sin tocar: al recargar la página tras un error del formulario se pierde lo escrito.
- **Avisar antes de publicar:** un gestor que hoy cambia ajustes o módulos deja de poder.
- El ZIP crece unos 210 KB por el kit (estimado, sin generar el ZIP).

## Hecho (2026-12-28)

- **Dev 2.1.0.2, sin publicar: perfiles y refuerzo de permisos** (D-037; `class-profiles.php`, `class-pos-guard.php`). Probada en staging con cajero y gestor, con VFWoo Invoices 2.0.1; falta con la 1.3.0.
- **Dev 2.1.0.3, sin publicar: alta, edición y baja de cajeros** en la página del bridge (D-038; `class-cashiers.php`). Probada en staging; falta con la 1.3.0.
- **Dev 2.1.0.4, sin publicar: botones +10/+100 de stock y «Resto con [método]» en el cobro** (D-039; módulo `split-pay`). Probada en staging; falta con la 1.3.0 y sin conexión.
- **Dev 2.1.0.5, sin publicar: cierre de caja** (D-040; módulo `closing`, tabla `vfwoo_pos_closings`). Probada en staging, también sin conexión; falta con la 1.3.0 y en una impresora térmica real.
- **Dev 2.1.0.6, sin publicar: propina** (D-041; módulo `tips`). Probada en staging con cajero y gestor, también sin conexión; falta con la 1.3.0 (solo mirado su código).
- **Dev 2.1.0.7, sin publicar: ofertas automáticas** (D-042; módulo `offers`). El cálculo está en `offers.js` y en `class-offers-calc.php`: si se toca uno, se toca el otro y se pasan los casos de `_dev/ofertas-casos.json` con `ofertas-casos.mjs` y `ofertas-casos.php`. Probada en staging con cajero y gestor, también sin conexión; falta con la 1.3.0.
- Visto y sin tocar: con un cupón, el cierre puede enseñar un céntimo de más a la vez en «bruto» y en «cupones» (redondeo del IVA por línea); el total y el IVA cuadran.
- Visto y sin tocar: el ticket sin conexión de Webkul, con o sin propina, sale con el total «[object Object]», el IVA a 0 y el cambio a 0.
- Visto y sin tocar: la ventana de cerrar de Webkul propone el efectivo con lo que tiene guardado ese navegador, y puede proponer de menos (D-040).
- Visto y sin tocar: en Productos, guardar un producto sin haber tocado la cantidad manda la cantidad que se leyó al abrirlo y puede pisar ventas hechas mientras tanto.
- **Comprobación final de la 2.1.0.7 (2026-12-29), en staging:** jornada completa (cobrar, pago compartido, clientes, ticket, PDF, anular, devolver y cerrar) y permisos, con cajero y con gestor: bien. Sin probar: VFWoo Invoices 1.3.0, WooCommerce 11.2.2, impresora térmica, Safari y tablet.
- Falta: páginas de `ayuda-caja/` por separar en cajero y gestor.

## Hecho (2026-11-23)

- **Publicada `pos-v2.1.0`.** Consolida las dev 2.0.0.1 a 2.0.0.6. Detalle en `CHANGELOG.md`, `release-notes.md` y `docs/funcionalidades-pos-bridge.md` (3.5).
- Venta sin conexión con inventario centralizado (D-036): probada en local por el usuario.
- Traducción es_ES revisada de Webkul 7.4.1 (1.835 textos); instalada en local.

## Release

- **Publicada `pos-v2.1.0` (2026-11-23):** commit `737cae1`; ZIP en `https://github.com/22MW/VFWoo-WCPOS-Bridge/releases/download/pos-v2.1.0/vfwoo-webkul-pos-bridge.zip` (49 archivos, contenido verificado, 112 KB). Rama `pos-release` en `ffb26c5`.
- Anterior: `pos-v2.0.0` (2026-11-17, commit `47ac75e`) y `pos-v0.1.1` a `pos-v0.1.4`.
- **`pos.vfwoo.online` está en la 2.1.0**, con Webkul 7.4.1 y la traducción copiada (visto el 2026-12-28). Actualizarlo pide `validar-deploy` y OK.
- Falta probar la actualización en un sitio de staging instalado desde el ZIP (la copia de desarrollo no se actualiza por diseño). Token de GitHub en `_dev/.env` (sin versionar).

## Pendiente

- **Sin probar de la 2.1.0:** vendedor con WCFM; Master Stock; Safari y tablet; tema oscuro y otro color primario con el diseño nuevo; fotos de variaciones; «Cambiar factura» (ventana) y aviso de catálogo con los componentes del POS.
- **Pruebas en `pos.local` de lo publicado en 2.0.0** (detalle en `roadmap.md`): activar el core y Verifactu (copia → desactivar el `vfwoo` antiguo → activar «VFWoo Invoices» y «VFWoo Verifactu» con su módulo); «Cambiar factura» con y sin Verifactu (empresa, país, cambio de cliente, F3 con la F2 aceptada); «Imprimir rectificativa» de #39212; Anular y Devolver con su confirmación (y en Safari); correo con PDF; plantilla de ticket propia con F1.
- **Tras actualizar Webkul:** repetir la prueba de venta sin conexión (la bandera `wk_pos_validate_product_at_pay` puede cambiar) y revisar la traducción (textos nuevos).
- **Opcional:** que el bridge lleve y cargue solo la traducción (hoy se copia a mano); `.json` para las pantallas JS nuevas de Webkul (asignación masiva…); service worker propio con alcance en `/pos` para arrancar la caja sin red.
- **Confirmar con la gestoría** el «mismo número» al hacer factura sin Verifactu.
- **Webkul:** el service worker de la 7.4.1 ya no da 404 pero no controla `/pos` (`temp/informe-soporte-webkul-service-worker.md` está desfasado; actualizarlo antes de enviarlo).
- **Esperando a VFWoo:** filtro `vfwoo_simplified_limit` (`temp/prompt-vfwoo-filtro-limite.md`), F3 y factura a clientes de otro país, tipo de documento (pasaporte), marcar como anulada una factura del core con el pedido cancelado. Ver `roadmap.md`.
- Decisión pendiente: devolver un solo producto desde el POS (Return POS de Webkul, hacerlo en el bridge o dejarlo en el escritorio).
- Abiertos sin tocar: estrategia de licencias de Webkul para demos; cuenta pública `vfwoo-cash` con la contraseña visible; teléfono de la empresa en el ticket; icono de «Chaqueta porteo»; `_import-tmp` y 4 productos con SKU duplicado (6072, 35949, 37679, 37694); precios (`comercial/`, sin versionar).
- **Datos de prueba en `pos.local` (borrar a mano):** productos «ZZ prueba borrar» (39223) y «ZZ prueba fotos borrar» (39225) en la papelera, y **9 imágenes `prueba-c0392b/27ae60/2980b9`** en la biblioteca (ids 39226-39234; WPML las triplica): el POS no puede borrar adjuntos, hay que hacerlo desde Medios.

## Siguiente paso

Terminar el admin con el kit (D-043), revisión del usuario en staging, preparar la versión estable con todo lo de la 2.1.0.2 en adelante y, con su OK, actualizar `pos.vfwoo.online`. Antes, probar con las versiones de VFWoo Invoices y WooCommerce que tenga ese sitio.
