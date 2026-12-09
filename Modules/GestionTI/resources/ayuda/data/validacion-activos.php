<?php

return [
    'titulo' => 'Validación de activos',
    'concepto' => 'Esta pantalla sirve para completar y corregir la ficha técnica de los equipos de cómputo (laptops y PCs) con lo que realmente se ve en el equipo: procesador, RAM, almacenamiento (capacidad), tipo de disco (SSD, NVMe o mecánico) y sistema operativo. Cada vez que se revisa un equipo en sitio se puede marcar como "validado físicamente", y queda registrado quién lo validó y cuándo. Los monitores no aparecen: no tienen esos datos.',
    'resuelve' => 'El inventario histórico llegó desde un Excel con datos faltantes ("N/A", "Por validar", vacíos) y sin tipo de disco. Aquí se van completando sin volver a tocar el Excel, y lo capturado y validado aquí manda: mientras un equipo esté validado físicamente, la importación del Excel ya no le cambia estos 5 datos. Las tarjetas de arriba muestran cuántos equipos faltan y cuántos ya están validados.',
    'proceso' => [
        'Entra con el filtro "Con datos pendientes" (el predeterminado) y, si te toca una sede o una empresa, filtra por ubicación o empresa. Los botones "Faltan: …" muestran cuántos equipos no tienen cada dato y filtran con un clic.',
        'Con el equipo enfrente, abre el lápiz de su fila, elige el procesador, la RAM, el almacenamiento, el tipo de disco y el sistema operativo, deja marcada la casilla "Marcar como validado físicamente" y guarda.',
        'Si hay muchos equipos que comparten el mismo dato (por ejemplo, todos los de 500 Gb que son mecánicos), márcalos con las casillas de la izquierda y usa "Asignar tipo de disco" para ponerlos de una sola vez. Esa asignación en bloque no cuenta como validación física.',
        'Si un valor no está en las listas (por ejemplo una RAM de 64 GB), agrégalo primero en Catálogos de Inventario y vuelve aquí.',
    ],
    'campos' => [
        ['nombre' => 'Buscador', 'explicacion' => 'Busca por código del activo, número de serie, service tag, hostname, nombre o número del empleado que lo tiene asignado.'],
        ['nombre' => 'Estado', 'explicacion' => '"Con datos pendientes" (le falta al menos uno de los 5 datos), "Sin validar físicamente", "Validados físicamente" o "Todos".'],
        ['nombre' => 'Filtros de tipo, ubicación y empresa', 'explicacion' => 'La empresa es la del empleado que tiene el equipo asignado (un equipo en stock no tiene empresa).'],
        ['nombre' => 'Faltan: …', 'explicacion' => 'Botones con el número de equipos a los que les falta cada dato. Un clic filtra la tabla por ese faltante; otro clic lo quita.'],
        ['nombre' => 'Falta', 'explicacion' => 'Etiqueta roja en la tabla: ese dato está vacío. No es un error, es lo que hay que capturar.'],
        ['nombre' => 'Capturar / validar ficha técnica (lápiz)', 'explicacion' => 'Abre la captura de los 5 datos del equipo. "Sin dato" deja el campo vacío. Con la casilla "Marcar como validado físicamente" se registra el usuario y la fecha; sin ella solo se guardan los datos.'],
        ['nombre' => 'Validado / Sin validar', 'explicacion' => 'Indica si el equipo ya fue revisado en sitio, con la fecha y el usuario que lo validó.'],
        ['nombre' => 'Quitar validación', 'explicacion' => 'Devuelve el equipo a "Sin validar". Úsalo solo si la validación fue un error: a partir de ese momento la importación del Excel vuelve a poder cambiar sus datos.'],
        ['nombre' => 'Asignar tipo de disco a los marcados', 'explicacion' => 'Pone el mismo tipo de disco a todos los equipos marcados. Los que ya están validados físicamente se omiten y se avisa cuántos fueron. No marca los equipos como validados.'],
        ['nombre' => 'Importación del Excel', 'explicacion' => 'Si se vuelve a importar el Excel de inventario, los equipos validados físicamente conservan procesador, RAM, almacenamiento, tipo de disco y sistema operativo; el resto de sus datos sí se actualiza. Los no validados se actualizan como siempre (el tipo de disco solo cambia cuando el texto de capacidad lo dice, por ejemplo "256 Gb SSD").'],
    ],
];
