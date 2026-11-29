<?php

return [
    \Preflow\Folio\FolioServiceProvider::class,
    // After Folio: rbac answers Folio's permission questions from the stored roles, and keeps the staff accounts.
    \Preflow\Rbac\RbacServiceProvider::class,
    // The block library's column layouts and texts; config/blocks.php switches its blocks on.
    \Preflow\BlockLibrary\BlockLibraryServiceProvider::class,
    \App\Providers\AppServiceProvider::class,
];
