<?php

declare(strict_types=1);

namespace Preflow\Folio\Analytics;

use Preflow\Folio\Extension\Attributes\FolioExtension;

/**
 * The analytics admin (preflow/analytics in Folio), Folio's built-in extension "analytics", there
 * when preflow/analytics is installed: the Analytics screen (Dashboard) under Dashboard in the
 * sidebar. It declares no permission: the package declares analytics.view. Its texts are the admin
 * group "analytics-admin" (lang/{locale}/analytics-admin.php).
 *
 * @since 0.99.0
 */
#[FolioExtension(name: 'analytics', label: 'Analytics', icon: 'ui-spark', version: '1.0.0', translations: 'analytics-admin')]
final class Extension extends \Preflow\Folio\Extension\Extension
{
}
