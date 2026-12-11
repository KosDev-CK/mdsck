<?php

return [
    'titulo' => 'Renovación tecnológica',
    'concepto' => 'Dashboard que mide qué tan obsoletos están los equipos de cómputo (laptops, PCs de escritorio y Mini PC) y en qué orden conviene renovarlos. Cada equipo recibe un puntaje según su antigüedad, disco, RAM y sistema operativo, y de ahí una prioridad: P1 Crítica, P2 Alta, P3 Media, P4 Baja o Sin obsolescencia.',
    'resuelve' => 'Planear el presupuesto de renovación con datos reales del inventario, sin armar Excel a mano. Los números se calculan contra la base de datos cada vez que abres la pantalla o pulsas "Actualizar", así que si validas un activo, corriges su ficha técnica o lo asignas a una persona, el siguiente refresco ya lo refleja.',
    'reglas' => [
        'Entran los equipos de cómputo que no están dados de baja. Monitores y demás periféricos no se evalúan.',
        'La antigüedad se cuenta desde la fecha de adquisición del activo hasta hoy. Un equipo sin fecha, o sin RAM, capacidad de disco o sistema operativo, suma 1 punto por dato faltante.',
        'El tipo de disco (SSD / HDD) solo suma si está definido en el activo: el sistema no lo adivina. Completa esos datos en "Validación de Activos" para que el análisis sea más fiel.',
        'Es P1 Crítica si el puntaje es 10 o más, si tiene más de 10 años o si usa Windows 7/8. P2: 7 a 9. P3: 4 a 6. P4: 1 a 3. Sin obsolescencia: 0.',
        'La ubicación y la empresa salen de la persona a quien está asignado el equipo; si está sin asignar, de la ubicación actual del activo.',
    ],
    'proceso' => [
        'Abre la pantalla: se cargan y calculan los equipos al momento. La parte superior muestra la fecha y hora del cálculo.',
        'Si hiciste cambios en el inventario mientras la tenías abierta, pulsa "Actualizar".',
        'Usa los filtros de la barra superior (antigüedad, S.O., RAM, disco, prioridad, tipo) para acotar el parque; todo el dashboard se recalcula con ellos.',
        'Captura el costo estimado por tipo de equipo en la calculadora para ver la inversión necesaria. Puedes excluir prioridades (por ejemplo, solo P1 y P2). Los costos se recuerdan en tu navegador.',
        'En "Prioridad de renovación por…" separa por ubicación, localidad, empresa, área o tipo; haz clic en un grupo para ver sus equipos en el listado y "Descargar Excel" para exportarlos.',
    ],
    'campos' => [
        ['nombre' => 'Actualizar', 'explicacion' => 'Vuelve a leer el inventario y recalcula todo. Conserva tus filtros.'],
        ['nombre' => 'Filtros', 'explicacion' => 'Cada filtro permite elegir uno o varios valores. Por defecto están todos seleccionados (parque completo).'],
        ['nombre' => 'Calculadora de presupuesto', 'explicacion' => 'Multiplica los equipos con obsolescencia (según filtros y prioridades marcadas) por el costo que captures para cada tipo de equipo.'],
        ['nombre' => 'Puntaje', 'explicacion' => 'Suma de puntos por antigüedad (0-6), disco mecánico (2), RAM (2-3), capacidad de disco menor a 512 GB (2) y sistema operativo (0-5). Mayor puntaje = más urgente.'],
        ['nombre' => 'Código', 'explicacion' => 'Código del activo; si tienes permiso de Ficha de Activo, abre su ficha.'],
        ['nombre' => 'Descargar Excel', 'explicacion' => 'Exporta el listado tal como está filtrado.'],
    ],
];
