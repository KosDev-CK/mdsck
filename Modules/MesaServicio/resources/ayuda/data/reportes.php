<?php

return [
    'titulo' => 'Reportes',
    'concepto' => 'Historial navegable de los cierres diario, semanal y mensual generados automáticamente por el sistema (Excel + resumen de métricas), con descarga directa desde aquí. La pestaña Backlog guarda el reporte de todo lo pendiente: se genera solo cada día y también bajo demanda.',
    'resuelve' => 'Antes de esta pantalla, los cierres solo se recibían por correo — si alguien lo borraba o no estaba en la lista de destinatarios en el momento del envío, se perdía el acceso al archivo. Aquí queda un historial siempre consultable.',
    'proceso' => [
        'Elige la pestaña según el tipo de cierre: "Diario", "Semanal" o "Cierre mensual".',
        'Los cierres se generan solos, en hora del centro de México: el diario todos los días a las 00:05, el semanal cada lunes a las 00:10 y el mensual el día 1 a las 00:15.',
        'Da clic en "Descargar" junto al cierre que quieras revisar.',
        'Para el backlog, entra a la pestaña "Backlog" y da clic en "Generar backlog actual". Se genera en segundo plano y te avisa la campanita al terminar (o si falla). Solo puede generarse uno a la vez.',
    ],
    'campos' => [
        ['nombre' => 'Periodo', 'explicacion' => 'El día (cierre diario), la semana de lunes a domingo (cierre semanal) o el mes (cierre mensual) que cubre ese reporte, contados de medianoche a medianoche en hora del centro de México. En el backlog es el día hasta el que se consideran tickets creados (el anterior a su emisión).'],
        ['nombre' => 'Tipo', 'explicacion' => '"Diario", "Semanal", "Mensual" o "Backlog". Los tres cierres incluyen un resumen por estado (con subtotales) y por técnico (completados, en curso y escalados a proveedor por separado). Los cierres semanal y mensual además agregan el backlog histórico: todos los tickets aún pendientes al cierre, sin importar cuándo se crearon, por técnico y por categoría. Solo el mensual agrega la métrica estimada de tickets combinados (folios que ServiceDesk Plus retira del listado al fusionar tickets).'],
        ['nombre' => 'Backlog', 'explicacion' => 'Todos los tickets pendientes creados hasta el día anterior a la emisión (hora del centro de México), sin límite de antigüedad, con resumen por estado, por grupo analítico y técnico (con subtotal por grupo), categoría y año de creación, el detalle completo y una hoja por cada grupo analítico ordenada por técnico. El grupo analítico de cada técnico se asigna en el catálogo de Técnicos; quienes no tienen grupo, y los tickets sin técnico, aparecen en "Sin grupo analítico". El estado es el que tiene hoy cada ticket en el sistema (no hay historial de estados), según la última sincronización con ServiceDesk Plus. Los tickets cuyo estado no está en el catálogo quedan fuera y el Excel indica cuántos son. Se genera automáticamente todos los días a las 00:45 (hora del centro de México); generarlo de nuevo el mismo día reemplaza al anterior. Los cambios de estado llegan con la sincronización de cada hora, y 3 días antes del cierre de mes un barrido compara todos los pendientes contra ServiceDesk Plus; los que ya no existen allá se marcan "Eliminado en SDP" y dejan de contar.'],
        ['nombre' => 'Total de tickets', 'explicacion' => 'En los cierres, los tickets creados en el periodo; en el backlog, todos los pendientes. Es la cifra al momento de generar el reporte: no se recalcula si después cambian los tickets.'],
        ['nombre' => 'Generado el', 'explicacion' => 'Fecha y hora (centro de México) en que el sistema generó ese reporte.'],
        ['nombre' => 'Descargar', 'explicacion' => 'Descarga el Excel completo con el resumen y el detalle de tickets del periodo.'],
    ],
];
