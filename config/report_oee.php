<?php

/*
|--------------------------------------------------------------------------
| Report OEE - configurazione reparti, macchine e team
|--------------------------------------------------------------------------
| Nuovo format inserimento OEE%: Availability Rate% per macchina/team/week,
| Performance rate% e ftr% per reparto. Le macchine sono configurate qui.
| In migrazione storica vengono importate anche righe 'coloring'.
*/

return [

    'teams' => ['A', 'B', 'C'],

    'departments' => [
        'buffering' => [
            'label' => 'BUFFERING',
            'machines' => ['MM1', 'MM2', 'MM3', 'MM4', 'TR45RFD', 'TR45RFO', 'TR60FD', 'TR60RF0'],
        ],
        'stranding' => [
            'label' => 'STRANDING',
            'machines' => ['SZ1', 'SZ2', 'SZ3', 'SZ4'],
        ],
        'jacketing' => [
            'label' => 'JACKETING',
            'machines' => ['TR100C3', 'TR120C1', 'TR120C2', 'TR120M', 'TR80SD'],
        ],
    ],

    // reparti riconosciuti nello storico ma non gestiti nel nuovo inserimento
    'legacy_departments' => ['coloring'],

    // mappatura reparto -> colonna efficienza su plant_costs
    'plant_cost_eff_map' => [
        'stranding' => 'of_eff_stranding',
        'buffering' => 'of_eff_buffering',
        'jacketing' => 'of_eff_sheathing',
    ],

    // settimane gestite dall'interfaccia (lo schema ne conserva 5 per lo storico)
    'weeks' => 4,
];
