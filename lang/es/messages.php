<?php

declare(strict_types=1);

return [
    'title' => 'Memoria de actividades',

    'permissions' => [
        'manage' => 'Gestionar las memorias de actividades',
        'manage_description' => 'Ver, crear, editar y borrar las memorias de actividades en el panel. Sin este permiso no se ven.',
    ],

    'reports' => [
        'navigation' => 'Memorias de actividades',
        'model' => [
            'singular' => 'memoria de actividades',
            'plural' => 'memorias de actividades',
        ],
        'fields' => [
            'fiscal_year' => 'Ejercicio',
            'starts_on' => 'Inicio del periodo',
            'ends_on' => 'Fin del periodo',
            'period' => 'Periodo',
            'status' => 'Estado',
            'generated_at' => 'Última generación',
        ],
        'helpers' => [
            'fiscal_year' => 'Se rellena con los años del periodo mientras no escribas otro, por ejemplo "Curso 2026-2027".',
            'ends_on' => 'Este día también entra en la memoria. Dos memorias no pueden compartir ningún día.',
        ],
        'statuses' => [
            'draft' => 'Borrador',
            'generating' => 'Generando',
            'closed' => 'Cerrada',
        ],
        'never_generated' => 'Sin generar',
        'validation' => [
            'fiscal_year' => 'Escribe el ejercicio en una sola línea, sin caracteres especiales de control.',
            'ends_before_it_starts' => 'El periodo no puede terminar antes de empezar.',
            'overlaps' => 'El periodo se solapa con el de la memoria ":year" (:period).',
        ],
        'edit_refused' => 'La memoria ya no es un borrador y no se puede editar',
        'delete' => [
            'description' => 'Se borra la memoria con todo su contenido y no se puede recuperar.',
            'confirmation' => 'Entiendo que la memoria se borra para siempre',
            'confirmation_missing' => 'Marca la casilla para borrar la memoria.',
            'refused' => 'La memoria se está generando y no se puede borrar',
        ],
    ],
];
