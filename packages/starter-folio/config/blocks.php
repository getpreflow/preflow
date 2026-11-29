<?php

// The blocks pages are built from. The starter's own (app/Components/Blocks) are found by
// themselves; the block library's are switched on here. The starter's `hero` and `text` replace
// the library's blocks with the same keys (`BlockRegistry::replaced()` names both), so the home page
// keeps its hero; the demo page /blocks shows the others.
return [
    'packages' => [
        'preflow/block-library' => true,
    ],
];
