<?php namespace ProcessWire;

class ProcessNativeAnalytics extends Process {

    public static function getModuleInfo() {
        return [
            'title' => 'NativeAnalytics Dashboard',
            'summary' => 'Dashboard for the NativeAnalytics module.',
            'version' => 1054,
            'author' => 'Pyxios - Roych (www.pyxios.com)',
            'permission' => 'nativeanalytics-view',
            'icon' => 'area-chart',
            'requires' => ['NativeAnalytics'],
            'page' => [
                'name' => 'native-analytics',
                'title' => 'Analytics',
            ],
        ];
    }


    /**
     * Return the nonce attribute for inline admin scripts when a CSP nonce exists.
     */
    protected function getScriptNonceAttribute() {
        try {
            $analytics = $this->wire('modules')->get('NativeAnalytics');
            if($analytics && method_exists($analytics, 'getScriptNonceAttribute')) {
                return (string) $analytics->getScriptNonceAttribute();
            }
        } catch(\Throwable $e) {
        }

        $nonce = '';
        $config = $this->wire('config');

        try {
            if($config && method_exists($config, 'cspNonce')) {
                $value = $config->cspNonce();
                if(is_string($value) && $value !== '') $nonce = $value;
            }
        } catch(\Throwable $e) {
            $nonce = '';
        }

        if($nonce === '' && $config) {
            try {
                $value = $config->get('cspNonce');
                if(is_string($value) && $value !== '') $nonce = $value;
                elseif($value === null) {
                    $value = $config->cspNonce;
                    if(is_string($value) && $value !== '') $nonce = $value;
                }
            } catch(\Throwable $e) {
                $nonce = '';
            }
        }

        if($nonce === '') {
            $headers = function_exists('headers_list') ? headers_list() : [];
            if($headers) {
                $headerText = implode("\n", $headers);
                if(preg_match('#^Content-Security-Policy(?:-Report-Only)?:.*\s(?:script-src|script-src-elem)\s+(?:[^;]+\s)?\'nonce-([A-Za-z0-9+/_=-]+)\'#mi', $headerText, $m)) {
                    $nonce = (string) $m[1];
                }
            }
        }

        $nonce = trim((string) $nonce);
        if($nonce === '' || !preg_match('/^[A-Za-z0-9+\/_=-]+$/', $nonce)) return '';
        return ' nonce="' . NativeAnalytics::h($nonce) . '"';
    }

    public function uninstall() {
        // The dashboard/process module must only remove its own admin page and registry
        // data. It must not cascade into uninstalling NativeAnalytics itself, because
        // the main module uninstall is the operation that intentionally drops stored
        // analytics tables. This keeps a direct dashboard uninstall non-destructive.
        try {
            $this->cleanupAdminPages();
            $this->cleanupModuleRegistry(['ProcessNativeAnalytics']);
            try {
                $this->wire('modules')->refresh();
            } catch(\Throwable $e) {
                $this->wire('log')->save('native-analytics', 'Modules refresh after dashboard uninstall failed: ' . $e->getMessage());
            }
        } finally {
            try {
                $session = $this->wire('session');
                if((string) $session->getFor('NativeAnalytics', 'uninstall_mode') === 'dashboard-direct') {
                    $session->removeFor('NativeAnalytics', 'uninstall_mode');
                }
            } catch(\Throwable $e) {
                // non-fatal during uninstall cleanup
            }
        }
    }

    protected function cleanupAdminPages() {
        try {
            $pages = $this->wire('pages');
            $adminRoot = (int) $this->wire('config')->adminRootPageID;
            $candidates = [];

            // Only this module's own page name is matched globally. A page named
            // "analytics" is removed below only when it runs ProcessNativeAnalytics,
            // so another module's (or the site's own) Analytics page is never deleted.
            foreach(['native-analytics'] as $name) {
                try {
                    $found = $pages->find('template=admin, include=all, name=' . $name . ', sort=-id');
                    foreach($found as $item) $candidates[$item->id] = $item;
                } catch(\Throwable $e) {
                }
            }

            if($adminRoot) {
                try {
                    $admin = $pages->get($adminRoot);
                    if($admin && $admin->id) {
                        foreach($admin->children('include=all, sort=-id') as $item) {
                            $processName = '';
                            try {
                                $proc = $item->get('process');
                                if(is_object($proc)) {
                                    if(isset($proc->className)) $processName = (string) $proc->className;
                                    elseif(isset($proc->name)) $processName = (string) $proc->name;
                                    else $processName = get_class($proc);
                                } else {
                                    $processName = (string) $proc;
                                }
                            } catch(\Throwable $e) {
                                $processName = '';
                            }
                            if($item->name === 'native-analytics' || ($item->name === 'analytics' && stripos($processName, 'ProcessNativeAnalytics') !== false) || stripos($processName, 'ProcessNativeAnalytics') !== false) {
                                $candidates[$item->id] = $item;
                            }
                        }
                    }
                } catch(\Throwable $e) {
                }
            }

            foreach($candidates as $item) {
                // Never touch an admin page that runs a different Process module.
                try {
                    $proc = $item->get('process');
                    $procName = is_object($proc) ? (string) ($proc->className ?? get_class($proc)) : (string) $proc;
                    if($procName !== '' && $procName !== '0' && !preg_match('/^\d+$/', $procName) && stripos($procName, 'ProcessNativeAnalytics') === false) continue;
                } catch(\Throwable $e) {
                }
                try {
                    foreach($item->children('include=all, sort=-id') as $child) {
                        $child->delete(true);
                    }
                } catch(\Throwable $e) {
                }
                try {
                    if(method_exists($item, 'setOutputFormatting')) $item->setOutputFormatting(false);
                    if(defined('ProcessWire\Page::statusSystem') && isset($item->status)) {
                        $item->status = $item->status & ~Page::statusSystem;
                    }
                    $item->delete(true);
                } catch(\Throwable $e) {
                    $this->wire('log')->save('native-analytics', 'Dashboard admin page delete failed for #' . (int) $item->id . ': ' . $e->getMessage());
                }
            }
        } catch(\Throwable $e) {
            $this->wire('log')->save('native-analytics', 'Dashboard admin page cleanup failed: ' . $e->getMessage());
        }
    }

    protected function cleanupModuleRegistry(array $classes) {
        try {
            $db = $this->wire('database');
            $prefix = (string) ($this->wire('config')->dbTablePrefix ?? '');
            $table = $prefix . 'modules';
            foreach($classes as $class) {
                $stmt = $db->prepare('DELETE FROM `' . $table . '` WHERE `class` = :class');
                $stmt->execute([':class' => $class]);
            }
        } catch(\Throwable $e) {
            $this->wire('log')->save('native-analytics', 'Module registry cleanup failed: ' . $e->getMessage());
        }
    }

public function ___execute() {
    /** @var NativeAnalytics $analytics */
    $analytics = $this->modules->get('NativeAnalytics');
    if(!$analytics) return ('<p>' . __('NativeAnalytics is not available.', __FILE__) . '</p>');

    if($this->user->hasPermission('nativeanalytics-manage') && $this->input->post('pwna_action')) {
        $this->handlePostActions($analytics);
    }

    $ctx = $this->getDashboardContext($analytics);
    $rangeMeta = $ctx['rangeMeta'];
    $pageId = $ctx['pageId'];
    $template = $ctx['template'];
    $activeTab = $this->getActiveTab();
    $engagementView = $this->getEngagementView();

    $this->config->styles->add($analytics->getAssetUrl('assets/admin.css') . '?v=' . rawurlencode($analytics->getAssetVersion('assets/admin.css')));
    $wireTabs = null;
    try {
        $wireTabs = $this->modules->get('JqueryWireTabs');
    } catch(\Throwable $e) {
        $wireTabs = null;
    }
    $this->headline($this->_('Analytics'));

    // Only the open tab is computed. The others hold a placeholder and are
    // requested when they are opened. The hook still sees every tab.
    $placeholders = [];
    foreach($this->getTabLabels() as $key => $label) $placeholders[$key] = $this->renderPendingTab($key);
    $tabContent = $this->getTabs($placeholders);
    $tabLabels = $this->getTabLabels();
    if(!isset($tabContent[$activeTab])) {
        $keys = array_keys($tabContent);
        $activeTab = $keys ? (string) reset($keys) : 'overview';
    }
    if(isset($tabContent[$activeTab], $placeholders[$activeTab])) {
        $panel = $this->renderDashboardTab($activeTab, $ctx);
        // str_replace keeps anything a hook has put around the placeholder
        $tabContent[$activeTab] = str_replace($placeholders[$activeTab], $panel, (string) $tabContent[$activeTab]);
    }

    $out = '';
    $out .= $this->renderInlineCssFallback();
    $out .= '<div class="pwna-app">';
    $out .= $this->renderBrandHeader($analytics);
    if($wireTabs) {
        $wireTabItems = [];
        foreach($tabContent as $key => $content) {
            $wireTabItems[$tabLabels[$key] ?? ucfirst((string) $key)] = $content;
        }
        $out .= '<div id="pwna-wiretabs" class="pwna-wiretabs pwna-tabs-booting">';
        $out .= $wireTabs->render($wireTabItems);
        $out .= '</div>';
    } else {
        $out .= '<div id="pwna-wiretabs" class="pwna-wiretabs">';
        $out .= $this->renderTabNav($activeTab, $rangeMeta, $pageId, $template, $ctx['compareMeta']['selected']);
        $out .= '<div class="pwna-tab-panels"><section class="pwna-tab-panel">' . ($tabContent[$activeTab] ?? '') . '</section></div>';
        $out .= '</div>';
    }

    $out .= $this->renderChartTooltipScript();
    $out .= $this->renderTableSearchScript();
    $out .= $this->renderExportDropdownScript();
    $out .= $this->renderHelperToolsScript();
    $out .= $this->renderAutoRefreshScript($rangeMeta, (int) $analytics->realtimeWindowMinutes, $pageId, $template);
    $out .= $this->renderPageSearchScript();
    $out .= $this->renderTabLoaderScript();
    if($wireTabs) $out .= $this->renderWireTabsScript($activeTab, $engagementView);
    $out .= '</div>';
    return $out;
}

/**
 * Range, comparison and filters of the current request.
 */
protected function getDashboardContext(NativeAnalytics $analytics) {
    $analytics->markDatesForBrowser();
    $rangeMeta = $this->getRangeMeta($analytics);
    $pageId = (int) $this->input->get('page_id');
    $template = $this->sanitizer->name($this->input->get('template'));
    $filters = [];
    if($pageId > 0) $filters['page_id'] = $pageId;
    if($template !== '') $filters['template'] = $template;
    return [
        'analytics' => $analytics,
        'rangeMeta' => $rangeMeta,
        'rangeSpec' => $rangeMeta['rangeSpec'],
        'compareMeta' => $this->getCompareMeta($analytics, $rangeMeta),
        'filters' => $filters,
        'pageId' => $pageId,
        'template' => $template,
    ];
}

/**
 * Compute (or read from the cache) the reports one tab needs, without rendering.
 */
protected function loadTabData($tab, array $ctx) {
    ['analytics' => $analytics, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'template' => $template] = $ctx;
    $data = ['templates' => $this->reportData('getBreakdown', ['template', $rangeSpec, 20, []])];
    switch($tab) {
        case 'overview':
            $data['summary'] = $this->reportData('getSummary', [$rangeSpec, $filters]);
            $data['quality'] = $this->reportData('getSessionQuality', [$rangeSpec, $filters]);
            $data['summary404'] = $this->reportData('get404Summary', [$rangeSpec]);
            $data['series'] = $this->reportData('getDailySeries', [$rangeSpec, $filters]);
            $data['hourlySeries'] = $this->reportData('getHourlySeries', [$rangeSpec['end_date'] ?? date('Y-m-d'), $filters]);
            $data['pages'] = $this->reportData('getTopPages', [$rangeSpec, 15, $filters]);
            $data['landing'] = $this->reportData('getTopLandingPages', [$rangeSpec, 10, $filters]);
            $data['exits'] = $this->reportData('getTopExitPages', [$rangeSpec, 10, $filters]);
            break;
        case 'engagement':
            $data['eventSummary'] = $this->reportData('getEventSummary', [$rangeSpec, $filters]);
            $data['eventFormSummary'] = $this->reportData('getEventSummary', [$rangeSpec, $filters, 'form']);
            $data['eventDownloadSummary'] = $this->reportData('getEventSummary', [$rangeSpec, $filters, 'download']);
            $data['eventContactSummary'] = $this->reportData('getEventSummary', [$rangeSpec, $filters, 'contact']);
            $data['eventNavigationSummary'] = $this->reportData('getEventSummary', [$rangeSpec, $filters, 'navigation']);
            $data['eventSeries'] = $this->reportData('getEventDailySeries', [$rangeSpec, $filters]);
            $data['topEvents'] = $this->reportData('getTopEvents', [$rangeSpec, 12, $filters]);
            $data['topEventTargets'] = $this->reportData('getTopEventTargets', [$rangeSpec, 12, $filters]);
            $data['topForms'] = $this->reportData('getTopEvents', [$rangeSpec, 10, $filters, 'form']);
            $data['topDownloads'] = $this->reportData('getTopEvents', [$rangeSpec, 10, $filters, 'download']);
            $data['topContacts'] = $this->reportData('getTopEvents', [$rangeSpec, 10, $filters, 'contact']);
            break;
        case 'goals':
            $data['goalStats'] = $this->reportData('getGoalStats', [$rangeSpec, $filters, true]);
            $data['goalSeries'] = $this->reportData('getGoalDailySeries', [$rangeSpec, $filters]);
            $data['topEvents'] = $this->reportData('getTopEvents', [$rangeSpec, 12, $filters]);
            $data['topEventTargets'] = $this->reportData('getTopEventTargets', [$rangeSpec, 12, $filters]);
            $data['pages'] = $this->reportData('getTopPages', [$rangeSpec, 15, $filters]);
            $data['landing'] = $this->reportData('getTopLandingPages', [$rangeSpec, 10, $filters]);
            break;
        case 'compare':
            $data['summary'] = $this->reportData('getSummary', [$rangeSpec, $filters]);
            $data['quality'] = $this->reportData('getSessionQuality', [$rangeSpec, $filters]);
            $data['summary404'] = $this->reportData('get404Summary', [$rangeSpec]);
            $data['series'] = $this->reportData('getDailySeries', [$rangeSpec, $filters]);
            $data += ['compareSummary' => [], 'compareQuality' => [], 'compareSummary404' => [], 'compareSeries' => []];
            if($compareMeta['enabled']) {
                $data['compareSummary'] = $this->reportData('getSummary', [$compareMeta['rangeSpec'], $filters]);
                $data['compareQuality'] = $this->reportData('getSessionQuality', [$compareMeta['rangeSpec'], $filters]);
                $data['compareSummary404'] = $this->reportData('get404Summary', [$compareMeta['rangeSpec']]);
                $data['compareSeries'] = $this->reportData('getDailySeries', [$compareMeta['rangeSpec'], $filters]);
            }
            break;
        case 'sources':
            $data['channels'] = $this->reportData('getTopChannels', [$rangeSpec, 12, $filters]);
            $data['attributedCampaigns'] = $this->reportData('getAttributedCampaigns', [$rangeSpec, 10, $filters]);
            $data['referrers'] = $this->reportData('getTopReferrers', [$rangeSpec, 10, $filters]);
            $data['searchTerms'] = $this->reportData('getTopSearchTerms', [$rangeSpec, 10, $filters]);
            $data['campaigns'] = $this->reportData('getTopCampaigns', [$rangeSpec, 10, $filters]);
            $data['top404'] = $this->reportData('getTop404Paths', [$rangeSpec, 12]);
            break;
        case 'tech':
            $data['browsers'] = $this->reportData('getBreakdown', ['browser', $rangeSpec, 10, $filters]);
            $data['devices'] = $this->reportData('getBreakdown', ['device_type', $rangeSpec, 10, $filters]);
            $data['os'] = $this->reportData('getBreakdown', ['os', $rangeSpec, 10, $filters]);
            $data['botTraffic'] = $this->reportData('getBotTrafficByReason', [$rangeSpec]);
            break;
        case 'funnel':
            $steps = $analytics->parseFunnelSteps((string) $analytics->funnelSteps);
            if(count($steps) >= 2) $this->reportData('getFunnelReport', [$steps, $rangeSpec, $filters]);
            break;
        case 'content':
            $contentFilters = $template !== '' ? ['template' => $template] : [];
            $this->reportData('getPageTrends', [$rangeSpec, 'down', 15, 10, $contentFilters]);
            $this->reportData('getPageTrends', [$rangeSpec, 'up', 15, 10, $contentFilters]);
            $this->reportData('getPagesWithoutVisits', [$rangeSpec, 50, $contentFilters], true);
            break;
    }
    return $data;
}

protected function renderDashboardTab($tab, array $ctx) {
    $methods = [
        'overview' => 'renderOverviewTab',
        'engagement' => 'renderEngagementTab',
        'goals' => 'renderGoalsTab',
        'funnel' => 'renderFunnelTab',
        'compare' => 'renderCompareTab',
        'sources' => 'renderSourcesTab',
        'content' => 'renderContentTab',
        'tech' => 'renderTechTab',
    ];
    if(!isset($methods[$tab])) return '';
    $this->openDataCache($ctx);
    $data = $this->loadTabData($tab, $ctx);
    $content = $this->{$methods[$tab]}($ctx, $data);
    return '<div class="pwna-tab-body" data-pwna-tab="' . NativeAnalytics::h($tab) . '"' . ($this->dataStale ? ' data-pwna-stale="1"' : '') . '>' . $content . '</div>';
}

protected function renderPendingTab($tab) {
    return '<div class="pwna-tab-body" data-pwna-tab="' . NativeAnalytics::h($tab) . '" data-pwna-pending="1"><div class="pwna-panel"><p class="pwna-note">' .
        __('Loading…', __FILE__) . '</p></div></div>';
}

/**
 * HTML of one tab, requested when the tab is opened or after its data was renewed.
 */
public function ___executePanel() {
    /** @var NativeAnalytics $analytics */
    $analytics = $this->modules->get('NativeAnalytics');
    if(!$analytics) $this->sendJsonResponse(['ok' => false]);
    $tab = $this->getActiveTab();
    // Tabs removed by a getTabs() hook are not available here either.
    if(!isset($this->getTabs([$tab => $this->renderPendingTab($tab)])[$tab])) $this->sendJsonResponse(['ok' => false], 404);
    // Release the PHP session before the slow part, so other admin requests of this
    // user do not wait. The form token has to exist before that.
    $this->session->CSRF->getTokenName();
    if(function_exists('session_write_close')) @session_write_close();
    try {
        $html = $this->renderDashboardTab($tab, $this->getDashboardContext($analytics));
    } catch(\Throwable $e) {
        $this->wire('log')->save('native-analytics', 'Dashboard tab "' . $tab . '" failed: ' . $e->getMessage());
        $this->sendJsonResponse(['ok' => false], 500);
    }
    $this->sendJsonResponse(['ok' => true, 'tab' => $tab, 'html' => $html]);
}

protected function renderOverviewTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $summary = $data['summary'];
    $quality = $data['quality'];
    $summary404 = $data['summary404'];
    $series = $data['series'];
    $hourlySeries = $data['hourlySeries'];
    $pages = $data['pages'];
    $landing = $data['landing'];
    $exits = $data['exits'];
    $current = $analytics->getCurrentVisitorsSummary((int) $analytics->realtimeWindowMinutes, $filters);
    $currentVisitors = $analytics->getCurrentVisitors((int) $analytics->realtimeWindowMinutes, 25, $filters);

    $overviewContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'overview');
    $overviewContent .= $this->renderCards($summary, $current, $summary404, $quality);
    $overviewContent .= '<div class="pwna-grid-2">';
    $overviewContent .= ('<div class="pwna-panel"><h2>' . __('Traffic trend', __FILE__) . '</h2><p class="pwna-note">' .
        __('Daily totals for the selected period.', __FILE__) . '</p>') . $analytics->renderLineChart($series, 'views',
        __('Traffic trend by day', __FILE__), [], 'daily') . '</div>';
    $overviewContent .= ('<div class="pwna-panel"><h2>' . __('Traffic by hour', __FILE__) . '</h2><p class="pwna-note">' .
        __('Hover a point to see the hour, views, uniques and sessions for the last day in the selected range.', __FILE__) . '</p>') . $analytics->renderLineChart($hourlySeries, 'views',
        __('Traffic by hour for selected day', __FILE__), [], 'hourly') . '</div>';
    $overviewContent .= '</div>';
    $overviewContent .= '<div class="pwna-grid-2">';
    $overviewContent .= $this->renderSimpleTable(__('Top pages', __FILE__), [
        __('Page', __FILE__),
        __('Views', __FILE__),
        __('Uniques', __FILE__),
        __('Sessions', __FILE__)], $this->mapTopPages($pages), true);
    $overviewContent .= $this->renderCurrentVisitorsPanel($analytics, $currentVisitors, (int) $analytics->realtimeWindowMinutes);
    $overviewContent .= '</div>';
    $overviewContent .= '<div class="pwna-grid-2">';
    $overviewContent .= $this->renderSimpleTable(__('Top landing pages', __FILE__), [
        __('Landing page', __FILE__),
        __('Sessions started', __FILE__)], $this->mapSessionPageRows($landing));
    $overviewContent .= $this->renderSimpleTable(__('Top exit pages', __FILE__), [
        __('Exit page', __FILE__),
        __('Sessions ended', __FILE__)], $this->mapSessionPageRows($exits));
    $overviewContent .= '</div>';
    return $overviewContent;
}

protected function renderEngagementTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $eventSummary = $data['eventSummary'];
    $eventFormSummary = $data['eventFormSummary'];
    $eventDownloadSummary = $data['eventDownloadSummary'];
    $eventContactSummary = $data['eventContactSummary'];
    $eventNavigationSummary = $data['eventNavigationSummary'];
    $eventSeries = $data['eventSeries'];
    $topEvents = $data['topEvents'];
    $topEventTargets = $data['topEventTargets'];
    $topForms = $data['topForms'];
    $topDownloads = $data['topDownloads'];
    $topContacts = $data['topContacts'];
    $engagementView = $this->getEngagementView();
    $engagementMetricsContent = $this->renderEventCards($eventSummary, $eventFormSummary, $eventDownloadSummary, $eventContactSummary, $eventNavigationSummary);
    $engagementMetricsContent .= ('<div class="pwna-panel"><h2>' . __('Engagement trend', __FILE__) . '</h2><p class="pwna-note">' .
        __('Tracked actions over time for the selected period.', __FILE__) . '</p>') . $analytics->renderLineChart($eventSeries, 'views',
        __('Tracked actions by day', __FILE__), ['views' =>
        __('Events', __FILE__), 'uniques' =>
        __('Uniques', __FILE__), 'sessions' =>
        __('Sessions', __FILE__)], 'events') . '</div>';
    $engagementMetricsContent .= '<div class="pwna-grid-2">';
    $engagementMetricsContent .= $this->renderSimpleTable(__('Top tracked actions', __FILE__), [
        __('Action', __FILE__),
        __('Events', __FILE__),
        __('Unique visitors', __FILE__),
        __('Sessions', __FILE__)], $this->mapEventRows($topEvents), true);
    $engagementMetricsContent .= $this->renderSimpleTable(__('Top action targets', __FILE__), [
        __('Target', __FILE__),
        __('Group', __FILE__),
        __('Events', __FILE__),
        __('Sessions', __FILE__)], $this->mapEventTargetRows($topEventTargets), true);
    $engagementMetricsContent .= '</div>';
    $engagementMetricsContent .= '<div class="pwna-grid-3">';
    $engagementMetricsContent .= $this->renderSimpleTable(__('Top form submits', __FILE__), [
        __('Action', __FILE__),
        __('Events', __FILE__),
        __('Sessions', __FILE__)], $this->mapEventRowsCompact($topForms));
    $engagementMetricsContent .= $this->renderSimpleTable(__('Top downloads', __FILE__), [
        __('Action', __FILE__),
        __('Events', __FILE__),
        __('Sessions', __FILE__)], $this->mapEventRowsCompact($topDownloads));
    $engagementMetricsContent .= $this->renderSimpleTable(__('Top contact clicks', __FILE__), [
        __('Action', __FILE__),
        __('Events', __FILE__),
        __('Sessions', __FILE__)], $this->mapEventRowsCompact($topContacts));
    $engagementMetricsContent .= '</div>';

    $engagementContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'engagement');
    $engagementContent .= $this->renderEngagementSubnav($engagementView);
    $engagementContent .= $this->renderEngagementPanels($engagementMetricsContent, $this->renderEventHelperPanel(), $engagementView);
    return $engagementContent;
}

protected function renderGoalsTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $goalStats = $data['goalStats'];
    $goalSeries = $data['goalSeries'];
    $topEvents = $data['topEvents'];
    $topEventTargets = $data['topEventTargets'];
    $pages = $data['pages'];
    $landing = $data['landing'];
    $goalSuggestions = $this->buildGoalSuggestions($topEvents, $topEventTargets, $pages, $landing);
    $goalsContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'goals');
    $goalsContent .= $this->renderGoalsIntroPanel();
    $goalsContent .= $this->renderGoalCards($goalStats);
    $goalsContent .= $this->renderGoalTrendPanel($analytics, $goalSeries, $goalStats);
    $goalsContent .= '<div class="pwna-grid-2">';
    $goalsContent .= $this->renderSimpleTable(__('Goals and conversion rates', __FILE__), [
        __('Goal', __FILE__),
        __('Rule', __FILE__),
        __('Type', __FILE__),
        __('Conversions', __FILE__),
        __('Unique visitors', __FILE__),
        __('Sessions', __FILE__),
        __('Rate', __FILE__)], $this->mapGoalRows($goalStats));
    $goalsContent .= $this->renderGoalQuickGuidePanel();
    $goalsContent .= '</div>';
    $goalsContent .= $this->renderGoalBuilderPanel($analytics, $goalStats, $goalSuggestions);
    return $goalsContent;
}

protected function renderFunnelTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $funnelContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'funnel');
    $funnelContent .= $this->renderFunnelPanel($analytics, $rangeSpec, $filters);
    return $funnelContent;
}

protected function renderCompareTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $summary = $data['summary'];
    $quality = $data['quality'];
    $summary404 = $data['summary404'];
    $series = $data['series'];
    $compareSummary = $data['compareSummary'];
    $compareQuality = $data['compareQuality'];
    $compareSummary404 = $data['compareSummary404'];
    $compareSeries = $data['compareSeries'];
    $compareContent = $this->renderCompareToolbar($rangeMeta, $compareMeta, $pageId, $template, $templates);
    $compareContent .= $this->renderComparePanel($analytics, $rangeMeta, $compareMeta, $summary, $compareSummary, $quality, $compareQuality, $summary404, $compareSummary404, $series, $compareSeries, $pageId, $template, $templates);
    return $compareContent;
}

protected function renderSourcesTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $channels = $data['channels'];
    $attributedCampaigns = $data['attributedCampaigns'];
    $referrers = $data['referrers'];
    $searchTerms = $data['searchTerms'];
    $campaigns = $data['campaigns'];
    $top404 = $data['top404'];
    $sourcesContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'sources');
    $sourcesContent .= '<div class="pwna-grid-2">';
    $sourcesContent .= $this->renderSimpleTable(__('Channels (first-touch sessions)', __FILE__), [
        __('Channel', __FILE__),
        __('Sessions', __FILE__),
        __('Unique visitors', __FILE__)], $this->mapSessionRows($channels));
    $sourcesContent .= $this->renderSimpleTable(__('Campaigns (first-touch sessions)', __FILE__), [
        __('Campaign', __FILE__),
        __('Sessions', __FILE__),
        __('Unique visitors', __FILE__)], $this->mapSessionRows($attributedCampaigns));
    $sourcesContent .= '</div>';
    $sourcesContent .= '<div class="pwna-grid-2">';
    $sourcesContent .= $this->renderSimpleTable(__('Top referrers', __FILE__), [
        __('Referrer', __FILE__),
        __('Views', __FILE__)], $this->mapGenericRows($referrers, 'referrer_host'), true);
    $sourcesContent .= $this->renderSimpleTable(__('Internal search terms', __FILE__), [
        __('Search term', __FILE__),
        __('Views', __FILE__)], $this->mapGenericRows($searchTerms, 'search_term'));
    $sourcesContent .= '</div>';
    $sourcesContent .= '<div class="pwna-grid-2">';
    $sourcesContent .= $this->renderSimpleTable(__('Campaigns / UTM traffic', __FILE__), [
        __('Campaign', __FILE__),
        __('Views', __FILE__),
        __('Uniques', __FILE__),
        __('Sessions', __FILE__)], $this->mapCampaignRows($campaigns));
    $sourcesContent .= $this->renderSimpleTable(__('404 pages', __FILE__), [
        __('Missing path', __FILE__),
        __('Hits', __FILE__),
        __('Unique visitors', __FILE__)], $this->map404Rows($top404), true);
    $sourcesContent .= '</div>';
    return $sourcesContent;
}

protected function renderContentTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $contentFilters = $template !== '' ? ['template' => $template] : [];
    $contentContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'content');
    $contentContent .= $this->renderContentInsights($analytics, $rangeSpec, $contentFilters);
    return $contentContent;
}

protected function renderTechTab(array $ctx, array $data) {
    ['analytics' => $analytics, 'rangeMeta' => $rangeMeta, 'rangeSpec' => $rangeSpec, 'compareMeta' => $compareMeta, 'filters' => $filters, 'pageId' => $pageId, 'template' => $template] = $ctx;
    $templates = $data['templates'];
    $browsers = $data['browsers'];
    $devices = $data['devices'];
    $os = $data['os'];
    $botTraffic = $data['botTraffic'];
    $techContent = $this->renderToolbar($rangeMeta, $pageId, $template, $templates, 'tech');
    $techContent .= '<div class="pwna-grid-3">';
    $techContent .= $this->renderSimpleTable(__('Browsers', __FILE__), [
        __('Browser', __FILE__),
        __('Views', __FILE__)], $this->mapGenericRows($browsers));
    $techContent .= $this->renderSimpleTable(__('Devices', __FILE__), [
        __('Device', __FILE__),
        __('Views', __FILE__)], $this->mapGenericRows($devices));
    $techContent .= $this->renderSimpleTable(__('Operating systems', __FILE__), [
        __('OS', __FILE__),
        __('Views', __FILE__)], $this->mapGenericRows($os));
    $techContent .= '</div>';
    $techContent .= $this->renderBotTrafficPanel($botTraffic);
    if($this->user->hasPermission('nativeanalytics-manage')) {
        $techContent .= $this->renderManageActions();
        $techContent .= $this->renderHealthPanel($analytics->getHealthSnapshot(true));
    }
    return $techContent;
}


    /* ------------------------------------------------------------------
     * Dashboard data cache
     *
     * Every report result is stored on its own, per range and filter, so tabs
     * share what they have in common and only the open tab has to be computed:
     *  - a result younger than the configured lifetime is used as it is;
     *  - an older one (up to 7 days) is shown at once, labelled with its time,
     *    renewed by a background request, and the tab is then loaded again;
     *  - without a stored result, or on "Refresh now", it is computed.
     * Current visitors and the health panel are never cached.
     * ------------------------------------------------------------------ */

    protected $dataCacheOn = false;
    protected $dataContext = '';        // cache key part: range, filters, language
    protected $dataAt = 0;              // oldest result used on this tab
    protected $dataStale = false;
    protected $dataMode = '';           // '' = normal, 'fresh' = compute all, 'renew' = compute what is out of date
    protected $dataSaveFailed = false;
    protected $dataRanges = [];
    protected $dataAnalytics = null;
    protected $dataLoaded = [];         // results already read in this request

    const DATA_MAX_STALE = 604800;

    protected function openDataCache(array $ctx) {
        $analytics = $ctx['analytics'];
        $rangeMeta = $ctx['rangeMeta'];
        $compareMeta = $ctx['compareMeta'];
        $this->dataAnalytics = $analytics;
        $this->dataCacheOn = (int) $analytics->getReportCacheSeconds() > 0;
        $this->dataAt = 0;
        $this->dataStale = false;
        $this->dataSaveFailed = false;
        $this->dataRanges = [
            'R' => $rangeMeta['rangeSpec'],
            'C' => !empty($compareMeta['enabled']) ? $compareMeta['rangeSpec'] : null,
            'compare' => (string) ($compareMeta['selected'] ?? ''),
        ];
        $language = $this->wire('user')->language;
        $this->dataContext = json_encode([
            // stored results hold formatted dates
            $analytics->getDateDisplayFormat() . ($analytics->marksDatesForBrowser() ? '|b' : ''),
            (string) $rangeMeta['selectedRange'], (int) $rangeMeta['rangeDays'], (string) $rangeMeta['fromDate'], (string) $rangeMeta['toDate'],
            $language ? (int) $language->id : 0,
        ]);
        if($this->dataMode === '' && $this->input->get('pwna_fresh')) $this->dataMode = 'fresh';
    }

    /**
     * Result of a NativeAnalytics report method, from the cache when possible.
     *
     * @param string $method
     * @param array $args
     * @param bool $perUser Result depends on the viewing user (edit links)
     */
    protected function reportData($method, array $args, $perUser = false) {
        $analytics = $this->dataAnalytics ?: $this->modules->get('NativeAnalytics');
        if(!$this->dataCacheOn) return $analytics->$method(...$args);

        $keyArgs = [];
        foreach($args as $arg) {
            if(is_array($arg) && isset($arg['start_date'], $arg['end_date'])) {
                // the same rolling range has other dates tomorrow: name it instead
                if($arg === $this->dataRanges['R']) $arg = 'R';
                else if($this->dataRanges['C'] !== null && $arg === $this->dataRanges['C']) $arg = 'C:' . $this->dataRanges['compare'];
                else $arg = $arg['start_date'] . '>' . $arg['end_date'];
            }
            $keyArgs[] = $arg;
        }
        $key = 'dash.' . md5($this->dataContext . '|' . $method . '|' . json_encode($keyArgs) . ($perUser ? '|u' . (int) $this->wire('user')->id : ''));

        // The same result can be needed twice on one tab.
        if(array_key_exists($key, $this->dataLoaded)) return $this->dataLoaded[$key];

        if($this->dataMode !== 'fresh') {
            $stored = $analytics->getReportCache($key);
            $age = $stored ? time() - (int) $stored['at'] : -1;
            $expired = $age > (int) $analytics->getReportCacheSeconds();
            $usable = $stored && array_key_exists('v', $stored['data']) && $age >= 0 && $age <= self::DATA_MAX_STALE;
            if($usable && !($expired && $this->dataMode === 'renew')) {
                $this->noteDataAge((int) $stored['at'], $expired);
                return $this->dataLoaded[$key] = $stored['data']['v'];
            }
        }
        $at = time();
        $value = $analytics->$method(...$args);
        if(!$analytics->saveReportCache($key, ['v' => $value], $at, self::DATA_MAX_STALE)) $this->dataSaveFailed = true;
        $this->noteDataAge($at, false);
        return $this->dataLoaded[$key] = $value;
    }

    protected function noteDataAge($at, $expired) {
        if(!$this->dataAt || $at < $this->dataAt) $this->dataAt = $at;
        if($expired) $this->dataStale = true;
    }

    protected function renderDataNote() {
        if(!$this->dataCacheOn || !$this->dataAnalytics) return '';
        $at = $this->dataAt > 0 ? $this->dataAt : time();
        $when = NativeAnalytics::h($this->dataAnalytics->formatDisplayDateTime(date('Y-m-d H:i:s', $at)));
        $out = ' <span class="pwna-note pwna-data-age">· '
            . sprintf(__('Data from %s.', __FILE__), $when);
        if($this->dataStale) {
            $out .= ' <span class="pwna-data-age-state">' .
                __('Updating…', __FILE__) . '</span>';
        }
        return $out . '</span>';
    }

    /**
     * Loads tabs when they are opened, and renews out-of-date data of the open tab.
     */
    protected function renderTabLoaderScript() {
        $base = $this->wire('page')->url;
        $cfg = [
            'panel' => $base . 'panel/',
            'renew' => $base . 'refresh-data/',
            't' => array_map(['\\ProcessWire\\NativeAnalytics', 'plain'], [
                'loading' => __('Loading…', __FILE__),
                'ready' => __('Newer data is ready.', __FILE__),
                'show' => __('Show it', __FILE__),
                'failed' => __('Update failed', __FILE__),
                'notLoaded' => __('This tab could not be loaded.', __FILE__),
                'retry' => __('Try again', __FILE__),
            ]),
        ];
        $json = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if($json === false) return '';
        $script = <<<'HTML'
<script__PWNA_NONCE__>
(function(){
  var cfg = __PWNA_JSON__;
  try {
    // "Refresh now" must not stay in the address: a later reload would compute everything again.
    var u = new URL(window.location.href);
    if(u.searchParams.has('pwna_fresh')) { u.searchParams.delete('pwna_fresh'); window.history.replaceState(null, '', u.toString()); }
  } catch(e) {}
  // Dates arrive as ISO values between two invisible marks (U+2063) when the date
  // format setting is "Same as your browser". Show them the way the date fields do.
  (function(){
    var mark = '\u2063', re = /\u2063(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}))?\u2063/g, fmtD, fmtT;
    try {
      fmtD = new Intl.DateTimeFormat(undefined, { year: 'numeric', month: '2-digit', day: '2-digit' });
      fmtT = new Intl.DateTimeFormat(undefined, { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
    } catch(e) { return; }
    function convert(text) {
      return text.replace(re, function(m, y, mo, d, h, mi) {
        var date = new Date(Number(y), Number(mo) - 1, Number(d), Number(h || 0), Number(mi || 0));
        try { return (h === undefined ? fmtD : fmtT).format(date); } catch(e) { return m.split(mark).join(''); }
      });
    }
    function apply(node) {
      if(node.nodeType === 3) {
        if(node.nodeValue.indexOf(mark) !== -1) node.nodeValue = convert(node.nodeValue);
        return;
      }
      if(node.nodeType !== 1 || /^(SCRIPT|STYLE)$/.test(node.tagName)) return;
      if((node.outerHTML || '').indexOf(mark) === -1) return;
      var els = [node].concat(Array.prototype.slice.call(node.querySelectorAll('*')));
      els.forEach(function(el){
        if(/^(SCRIPT|STYLE)$/.test(el.tagName)) return;
        Array.prototype.forEach.call(el.attributes, function(at){
          if(at.value.indexOf(mark) !== -1) el.setAttribute(at.name, convert(at.value));
        });
        Array.prototype.forEach.call(el.childNodes, function(child){
          if(child.nodeType === 3 && child.nodeValue.indexOf(mark) !== -1) child.nodeValue = convert(child.nodeValue);
        });
      });
    }
    window.PWNA_dateText = convert;
    apply(document.body);
    if(!window.MutationObserver) return;
    // Tabs, live updates and tooltips add content later.
    new MutationObserver(function(list){
      list.forEach(function(m){ Array.prototype.forEach.call(m.addedNodes, apply); });
    }).observe(document.body, { childList: true, subtree: true });
  })();
  var busy = {};
  function body(tab) { return document.querySelector('.pwna-tab-body[data-pwna-tab="' + tab + '"]'); }
  function urlFor(base, tab) {
    var url = new URL(base, window.location.origin);
    new URL(window.location.href).searchParams.forEach(function(v, k){ if(k !== 'pwna_fresh') url.searchParams.set(k, v); });
    url.searchParams.set('tab', tab);
    return url.toString();
  }
  function getJson(url) {
    return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function(r){ return r.ok ? r.json() : Promise.reject(r.status); })
      .then(function(d){ return (d && d.ok) ? d : Promise.reject('failed'); });
  }
  function state(tab, text, linkText, onClick) {
    var el = body(tab); el = el ? el.querySelector('.pwna-data-age-state') : null;
    if(!el) return;
    el.textContent = text + (linkText ? ' ' : '');
    if(!linkText) return;
    var a = document.createElement('a'); a.href = '#'; a.textContent = linkText;
    a.addEventListener('click', function(e){ e.preventDefault(); onClick(); });
    el.appendChild(a);
  }
  function watch(el) {
    ['input', 'change'].forEach(function(ev){ el.addEventListener(ev, function(e){
      if(/^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName)) el.setAttribute('data-pwna-touched', '1');
    }); });
  }
  // Load the HTML of a tab. renewed = its data was just renewed, do not renew again.
  function load(tab, renewed) {
    var el = body(tab);
    if(!el || busy[tab]) return;
    busy[tab] = true;
    getJson(urlFor(cfg.panel, tab)).then(function(d){
      busy[tab] = false;
      var holder = document.createElement('div');
      holder.innerHTML = d.html;
      var next = holder.firstElementChild;
      if(!next) return Promise.reject('empty');
      el.replaceWith(next);
      watch(next);
      (window.PWNA_inits || []).forEach(function(init){ try { init(); } catch(e) {} });
      remember(next);
      if(next.getAttribute('data-pwna-stale') === '1') { if(renewed) state(tab, cfg.t.failed); else renew(tab); }
    }).catch(function(){
      busy[tab] = false;
      if(el.getAttribute('data-pwna-pending') !== '1') { state(tab, cfg.t.failed); return; }
      var p = el.querySelector('.pwna-note');
      if(!p) return;
      p.textContent = cfg.t.notLoaded + ' ';
      var a = document.createElement('a'); a.href = urlFor(window.location.pathname, tab); a.textContent = cfg.t.retry;
      p.appendChild(a);
    });
  }
  function renew(tab) {
    var tries = 0;
    (function run(){
      getJson(urlFor(cfg.renew, tab)).then(function(d){
        // Another request is computing the same data: wait for it.
        if(d.busy) { if(++tries > 20) return Promise.reject('busy'); window.setTimeout(run, 3000); return; }
        var el = body(tab);
        if(el && el.getAttribute('data-pwna-touched') === '1') state(tab, cfg.t.ready, cfg.t.show, function(){ load(tab, true); });
        else load(tab, true);
      }).catch(function(){ state(tab, cfg.t.failed); });
    })();
  }
  // A tab that is still loading keeps the height of the tab shown before it.
  // Otherwise the page gets short for a moment, the scrollbar goes away and the layout jumps.
  var lastHeight = 0;
  function remember(el) { if(el && el.offsetHeight > 0 && el.getAttribute('data-pwna-pending') !== '1') lastHeight = el.offsetHeight; }
  window.PWNA_openTab = function(tab) {
    var el = body(tab);
    if(!el) return;
    if(el.getAttribute('data-pwna-pending') !== '1') { remember(el); return; }
    el.style.minHeight = Math.max(lastHeight, window.innerHeight) + 'px';
    load(tab, false);
  };
  document.querySelectorAll('.pwna-tab-body').forEach(function(el){
    watch(el);
    remember(el);
    if(el.getAttribute('data-pwna-stale') === '1') renew(el.getAttribute('data-pwna-tab'));
  });
})();
</script>
HTML;
        return str_replace(['__PWNA_NONCE__', '__PWNA_JSON__'], [$this->getScriptNonceAttribute(), $json], $script);
    }

    /**
     * Background renewal: compute the out-of-date reports of one tab. No HTML is rendered.
     * "ok" means the new data is stored, so a reload of the tab will find it.
     */
    public function ___executeRefreshData() {
        $analytics = $this->modules->get('NativeAnalytics');
        if(!$analytics || (int) $analytics->getReportCacheSeconds() <= 0) $this->sendJsonResponse(['ok' => false]);
        $tab = $this->getActiveTab();
        $ctx = $this->getDashboardContext($analytics);
        if(function_exists('session_write_close')) @session_write_close(); // do not block other admin requests meanwhile
        @set_time_limit(120);
        $this->openDataCache($ctx);
        // One renewal per tab, range and filter; other reports are not held up.
        $lock = 'renew.' . md5($tab . '|' . $this->dataContext . '|' . json_encode($ctx['filters']) . '|' . $ctx['compareMeta']['selected']);
        if(!$analytics->lockReportCache($lock)) $this->sendJsonResponse(['ok' => true, 'busy' => true]);
        $this->dataMode = 'renew';
        $ok = true;
        try {
            $this->loadTabData($tab, $ctx);
            if($this->dataSaveFailed) {
                $ok = false;
                $this->wire('log')->save('native-analytics', 'Dashboard data could not be stored in the cache.');
            }
        } catch(\Throwable $e) {
            $ok = false;
            $this->wire('log')->save('native-analytics', 'Dashboard data refresh failed: ' . $e->getMessage());
        }
        $analytics->unlockReportCache($lock);
        $this->sendJsonResponse(['ok' => $ok, 'at' => (int) $this->dataAt]);
    }

    public function ___executeExport() {
        /** @var NativeAnalytics $analytics */
        $analytics = $this->modules->get('NativeAnalytics');
        $rangeMeta = $this->getRangeMeta($analytics);
        $pageId = (int) $this->input->get('page_id');
        $template = $this->sanitizer->name($this->input->get('template'));
        $exportType = $this->sanitizer->name($this->input->get('export_type') ?: 'pages');
        $filters = [];
        if($pageId > 0) $filters['page_id'] = $pageId;
        if($template !== '') $filters['template'] = $template;

        $fp = fopen('php://temp', 'r+');
        $this->writeCsvRow($fp, ['range', NativeAnalytics::plain($rangeMeta['label'])]);

        if($exportType === 'referrers') {
            $rows = $analytics->getTopReferrers($rangeMeta['rangeSpec'], 500, $filters);
            $this->writeCsvRow($fp, ['referrer', 'views']);
            foreach($rows as $row) $this->writeCsvRow($fp, [$row['referrer_host'], $row['views']]);
        } elseif($exportType === '404s') {
            $rows = $analytics->getTop404Paths($rangeMeta['rangeSpec'], 500);
            $this->writeCsvRow($fp, ['path', 'hits', 'unique_visitors']);
            foreach($rows as $row) $this->writeCsvRow($fp, [$row['path'], $row['views'], $row['uniques']]);
        } elseif($exportType === 'events') {
            $rows = $analytics->getTopEvents($rangeMeta['rangeSpec'], 500, $filters);
            $this->writeCsvRow($fp, ['event_name', 'event_group', 'event_label', 'events', 'unique_visitors', 'sessions']);
            foreach($rows as $row) $this->writeCsvRow($fp, [$row['event_name'], $row['event_group'], $row['event_label'], $row['events'], $row['uniques'], $row['sessions']]);
        } else {
            // Default: pages
            $rows = $analytics->getTopPages($rangeMeta['rangeSpec'], 500, $filters);
            $this->writeCsvRow($fp, ['page_id', 'title', 'template', 'path', 'views', 'uniques', 'sessions']);
            foreach($rows as $row) $this->writeCsvRow($fp, [$row['page_id'], $row['page_title'], $row['template'], $row['path'], $row['views'], $row['uniques'], $row['sessions']]);
        }

        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);
        $this->sendDownloadResponse((string) $csv, 'text/csv; charset=utf-8', 'native-analytics-' . $exportType . '-' . date('Ymd-His') . '.csv');
    }

    public function ___executePdf() {
        /** @var NativeAnalytics $analytics */
        $analytics = $this->modules->get('NativeAnalytics');
        $report = $this->buildReportData($analytics);
        $lines = $this->buildReportLines($report);
        $pdf = $this->buildSimplePdf($lines);
        $this->sendDownloadResponse($pdf, 'application/pdf', 'native-analytics-report-' . date('Ymd-His') . '.pdf');
    }

    public function ___executeDocx() {
        /** @var NativeAnalytics $analytics */
        $analytics = $this->modules->get('NativeAnalytics');
        if(!class_exists('ZipArchive')) {
            throw new WireException(__('ZipArchive is required for DOCX export.', __FILE__));
        }
        $report = $this->buildReportData($analytics);
        $lines = $this->buildReportLines($report);
        $docx = $this->buildSimpleDocx($lines);
        $this->sendDownloadResponse($docx, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'native-analytics-report-' . date('Ymd-His') . '.docx');
    }

    protected function sendJsonResponse(array $payload, $statusCode = 200) {
        if(function_exists('session_write_close')) @session_write_close();
        while(ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code((int) $statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        exit;
    }

    public function ___executePageSearch() {
        if(!$this->user->hasPermission('nativeanalytics-view')) {
            $this->sendJsonResponse(['ok' => false, 'results' => []], 403);
        }
        /** @var NativeAnalytics $analytics */
        $analytics = $this->modules->get('NativeAnalytics');
        $term = trim((string) $this->input->get('q'));
        $limit = max(1, min(20, (int) ($this->input->get('limit') ?: 10)));
        $termLength = function_exists('mb_strlen') ? mb_strlen($term) : strlen($term);
        if($term === '' || $termLength < 2 || !$analytics || !method_exists($analytics, 'searchPagesWithData')) {
            $this->sendJsonResponse(['ok' => true, 'results' => []]);
        }
        $rows = $analytics->searchPagesWithData($term, $limit);
        $results = [];
        foreach($rows as $row) {
            $pageId = (int) ($row['page_id'] ?? 0);
            $title = trim(strip_tags((string) ($row['page_title'] ?? '')));
            $path = (string) ($row['path'] ?? '');
            $template = (string) ($row['template'] ?? '');
            $label = ($title !== '' ? $title : ($path !== '' ? $path : ('Page #' . $pageId)));
            if($path !== '') $label .= ' — ' . $path;
            $results[] = [
                'page_id' => $pageId,
                'title' => $title,
                'path' => $path,
                'template' => $template,
                'views' => (int) ($row['views'] ?? 0),
                'label' => $label,
            ];
        }
        $this->sendJsonResponse(['ok' => true, 'results' => $results]);
    }

    /**
     * Write one CSV row with formula-injection protection. Paths, referrers and
     * event names/labels come from visitors' browsers; a cell starting with
     * = + - @ (or tab/CR) would run as a formula in Excel/Sheets, so such text
     * cells get a leading apostrophe. Numeric values are left untouched.
     */
    protected function writeCsvRow($fp, array $row) {
        fputcsv($fp, $this->csvSafeCells($row), ',', '"', '\\');
    }

    protected function csvSafeCells(array $row) {
        return array_map(function($cell) {
            if(!is_string($cell) || $cell === '' || is_numeric($cell)) return $cell;
            return strpbrk($cell[0], "=+-@\t\r") !== false ? "'" . $cell : $cell;
        }, $row);
    }

    protected function sendDownloadResponse($content, $contentType, $filename) {
        if(function_exists('session_write_close')) @session_write_close();
        while(ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', (string) $filename) . '"');
        header('Content-Length: ' . strlen((string) $content));
        header('Cache-Control: private, must-revalidate');
        header('Pragma: public');
        header('X-Content-Type-Options: nosniff');
        echo $content;
        exit;
    }

protected function buildReportData(NativeAnalytics $analytics) {
    $rangeMeta = $this->getRangeMeta($analytics);
    $pageId = (int) $this->input->get('page_id');
    $template = $this->sanitizer->name($this->input->get('template'));
    $filters = [];
    if($pageId > 0) $filters['page_id'] = $pageId;
    if($template !== '') $filters['template'] = $template;
    $compareMeta = $this->getCompareMeta($analytics, $rangeMeta);
    $report = [
        'generated_at' => $analytics->formatDisplayDateTime(date('Y-m-d H:i:s')), 
        'range_label' => NativeAnalytics::plain($rangeMeta['label']),
        'filters_label' => NativeAnalytics::plain($this->buildFilterLabel($filters)),
        'compare_meta' => $compareMeta,
        'summary' => $analytics->getSummary($rangeMeta['rangeSpec'], $filters),
        'quality' => $analytics->getSessionQuality($rangeMeta['rangeSpec'], $filters),
        'summary404' => $analytics->get404Summary($rangeMeta['rangeSpec']),
        'top_pages' => $analytics->getTopPages($rangeMeta['rangeSpec'], 10, $filters),
        'landing' => $analytics->getTopLandingPages($rangeMeta['rangeSpec'], 10, $filters),
        'exits' => $analytics->getTopExitPages($rangeMeta['rangeSpec'], 10, $filters),
        'referrers' => $analytics->getTopReferrers($rangeMeta['rangeSpec'], 10, $filters),
        'search_terms' => $analytics->getTopSearchTerms($rangeMeta['rangeSpec'], 10, $filters),
        'campaigns' => $analytics->getTopCampaigns($rangeMeta['rangeSpec'], 10, $filters),
        'paths404' => $analytics->getTop404Paths($rangeMeta['rangeSpec'], 10),
        'event_summary' => $analytics->getEventSummary($rangeMeta['rangeSpec'], $filters),
        'top_events' => $analytics->getTopEvents($rangeMeta['rangeSpec'], 10, $filters),
        'top_event_targets' => $analytics->getTopEventTargets($rangeMeta['rangeSpec'], 10, $filters),
    ];
    if($compareMeta['enabled']) {
        $report['compare'] = [
            'label' => NativeAnalytics::plain($compareMeta['label']),
            'summary' => $analytics->getSummary($compareMeta['rangeSpec'], $filters),
            'quality' => $analytics->getSessionQuality($compareMeta['rangeSpec'], $filters),
            'summary404' => $analytics->get404Summary($compareMeta['rangeSpec']),
        ];
    }
    return $report;
}

protected function buildReportLines(array $report) {
    $lines = [];
    $lines[] = NativeAnalytics::plain(__('NativeAnalytics report', __FILE__));
    $lines[] = (NativeAnalytics::plain(__('Generated:', __FILE__)) . ' ') . $report['generated_at'];
    $lines[] = (NativeAnalytics::plain(__('Range:', __FILE__)) . ' ') . $report['range_label'];
    $lines[] = (NativeAnalytics::plain(__('Filters:', __FILE__)) . ' ') . $report['filters_label'];
    $lines[] = '';
    $lines[] = NativeAnalytics::plain(__('Summary', __FILE__));
    $lines[] = (NativeAnalytics::plain(__('Views:', __FILE__)) . ' ') . number_format((int) ($report['summary']['views'] ?? 0));
    $lines[] = (NativeAnalytics::plain(__('Unique visitors:', __FILE__)) . ' ') . number_format((int) ($report['summary']['uniques'] ?? 0));
    $lines[] = (NativeAnalytics::plain(__('Sessions:', __FILE__)) . ' ') . number_format((int) ($report['summary']['sessions'] ?? 0));
    $lines[] = (NativeAnalytics::plain(__('Avg pages / session:', __FILE__)) . ' ') . number_format((float) ($report['quality']['avg_pages_per_session'] ?? 0), 2);
    $lines[] = (NativeAnalytics::plain(__('Single-page rate:', __FILE__)) . ' ') . number_format((float) ($report['quality']['single_page_rate'] ?? 0), 1) . '%';
    $lines[] = NativeAnalytics::plain(__('404 hits', __FILE__)) . ': ' . number_format((int) ($report['summary404']['views'] ?? 0));
    $lines[] = (NativeAnalytics::plain(__('Tracked actions:', __FILE__)) . ' ') . number_format((int) ($report['event_summary']['events'] ?? 0));
    $lines[] = (NativeAnalytics::plain(__('Action sessions:', __FILE__)) . ' ') . number_format((int) ($report['event_summary']['sessions'] ?? 0));
    $lines[] = '';

    if(!empty($report['compare'])) {
        $lines[] = NativeAnalytics::plain(__('Comparison', __FILE__));
        $lines[] = (NativeAnalytics::plain(__('Compared against:', __FILE__)) . ' ') . (string) ($report['compare']['label'] ?? '');
        $lines[] = (NativeAnalytics::plain(__('Views:', __FILE__)) . ' ') . number_format((int) ($report['compare']['summary']['views'] ?? 0)) . ' (' . $this->formatDeltaText((float) ($report['summary']['views'] ?? 0), (float) ($report['compare']['summary']['views'] ?? 0)) . ')';
        $lines[] = (NativeAnalytics::plain(__('Unique visitors:', __FILE__)) . ' ') . number_format((int) ($report['compare']['summary']['uniques'] ?? 0)) . ' (' . $this->formatDeltaText((float) ($report['summary']['uniques'] ?? 0), (float) ($report['compare']['summary']['uniques'] ?? 0)) . ')';
        $lines[] = (NativeAnalytics::plain(__('Sessions:', __FILE__)) . ' ') . number_format((int) ($report['compare']['summary']['sessions'] ?? 0)) . ' (' . $this->formatDeltaText((float) ($report['summary']['sessions'] ?? 0), (float) ($report['compare']['summary']['sessions'] ?? 0)) . ')';
        $lines[] = (NativeAnalytics::plain(__('Avg pages / session:', __FILE__)) . ' ') . number_format((float) ($report['compare']['quality']['avg_pages_per_session'] ?? 0), 2) . ' (' . $this->formatDeltaText((float) ($report['quality']['avg_pages_per_session'] ?? 0), (float) ($report['compare']['quality']['avg_pages_per_session'] ?? 0), 1) . ')';
        $lines[] = (NativeAnalytics::plain(__('Single-page rate:', __FILE__)) . ' ') . number_format((float) ($report['compare']['quality']['single_page_rate'] ?? 0), 1) . '% (' . $this->formatDeltaText((float) ($report['quality']['single_page_rate'] ?? 0), (float) ($report['compare']['quality']['single_page_rate'] ?? 0), 1) . ')';
        $lines[] = NativeAnalytics::plain(__('404 hits', __FILE__)) . ': ' . number_format((int) ($report['compare']['summary404']['views'] ?? 0)) . ' (' . $this->formatDeltaText((float) ($report['summary404']['views'] ?? 0), (float) ($report['compare']['summary404']['views'] ?? 0)) . ')';
        $lines[] = '';
    }

    $sections = [
        NativeAnalytics::plain(__('Top pages', __FILE__)) => [$report['top_pages'], 'page'],
        NativeAnalytics::plain(__('Top landing pages', __FILE__)) => [$report['landing'], 'session_page'],
        NativeAnalytics::plain(__('Top exit pages', __FILE__)) => [$report['exits'], 'session_page'],
        NativeAnalytics::plain(__('Top referrers', __FILE__)) => [$report['referrers'], 'referrer'],
        NativeAnalytics::plain(__('Internal search terms', __FILE__)) => [$report['search_terms'], 'search'],
        'Campaigns / UTM traffic' => [$report['campaigns'], 'campaign'],
        NativeAnalytics::plain(__('404 pages', __FILE__)) => [$report['paths404'], '404'],
        NativeAnalytics::plain(__('Top tracked actions', __FILE__)) => [$report['top_events'], 'event'],
        NativeAnalytics::plain(__('Top action targets', __FILE__)) => [$report['top_event_targets'], 'event_target'],
    ];

    foreach($sections as $title => $bundle) {
        [$rows, $type] = $bundle;
        $lines[] = $title;
        if(!$rows) {
            $lines[] = NativeAnalytics::plain(__('No data.', __FILE__));
            $lines[] = '';
            continue;
        }
        $i = 1;
        foreach($rows as $row) {
            $lines[] = $this->formatReportRow($row, $type, $i);
            $i++;
        }
        $lines[] = '';
    }

    return $lines;
}

    protected function formatReportRow(array $row, $type, $index) {
        if($type === 'page') {
            $label = trim(strip_tags((string) (($row['page_title'] ?? '') ?: ($row['path'] ?? ''))));
            return $index . '. ' . $label . ' | ' . (string) ($row['path'] ?? '/') . (' ' . NativeAnalytics::plain(__('| views', __FILE__)) . ' ') . (int) ($row['views'] ?? 0) . ', uniques ' . (int) ($row['uniques'] ?? 0) . ', sessions ' . (int) ($row['sessions'] ?? 0);
        }
        if($type === 'session_page') {
            $label = trim(strip_tags((string) (($row['page_title'] ?? '') ?: ($row['path'] ?? ''))));
            return $index . '. ' . $label . ' | ' . (string) ($row['path'] ?? '/') . (' ' . NativeAnalytics::plain(__('| sessions', __FILE__)) . ' ') . (int) ($row['sessions'] ?? 0);
        }
        if($type === 'referrer') {
            return $index . '. ' . (string) ($row['referrer_host'] ?? '—') . (' ' . NativeAnalytics::plain(__('| views', __FILE__)) . ' ') . (int) ($row['views'] ?? 0);
        }
        if($type === 'search') {
            return $index . '. ' . (string) ($row['search_term'] ?? '—') . (' ' . NativeAnalytics::plain(__('| views', __FILE__)) . ' ') . (int) ($row['views'] ?? 0);
        }
        if($type === 'campaign') {
            return $index . '. ' . (string) ($row['label'] ?? '—') . (' ' . NativeAnalytics::plain(__('| views', __FILE__)) . ' ') . (int) ($row['views'] ?? 0) . ', uniques ' . (int) ($row['uniques'] ?? 0) . ', sessions ' . (int) ($row['sessions'] ?? 0);
        }
        if($type === '404') {
            return $index . '. ' . (string) ($row['path'] ?? '—') . (' ' . NativeAnalytics::plain(__('| hits', __FILE__)) . ' ') . (int) ($row['views'] ?? 0) . ', uniques ' . (int) ($row['uniques'] ?? 0);
        }
        if($type === 'event') {
            return $index . '. ' . (string) ($row['event_group'] ?? 'custom') . ' / ' . (string) ($row['event_name'] ?? 'event') . ' | ' . (string) ($row['event_label'] ?? '') . (' ' . NativeAnalytics::plain(__('| events', __FILE__)) . ' ') . (int) ($row['events'] ?? 0) . ', sessions ' . (int) ($row['sessions'] ?? 0);
        }
        if($type === 'event_target') {
            return $index . '. ' . (string) ($row['event_target'] ?? '—') . ' | ' . (string) ($row['event_group'] ?? '') . (' ' . NativeAnalytics::plain(__('| events', __FILE__)) . ' ') . (int) ($row['events'] ?? 0) . ', sessions ' . (int) ($row['sessions'] ?? 0);
        }
        return $index . '. ' . json_encode($row);
    }

    protected function buildSimplePdf(array $lines) {
        $pages = array_chunk($lines, 44);
        $objects = [];
        $objects[1] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[2] = 'PAGES_PLACEHOLDER';
        $pageNum = 3;
        $kids = [];

        foreach($pages as $pageLines) {
            $pageObj = $pageNum;
            $contentObj = $pageNum + 1;
            $kids[] = $pageObj . ' 0 R';
            $stream = "BT
/F1 10 Tf
14 TL
50 790 Td
";
            foreach($pageLines as $line) {
                $stream .= '(' . $this->escapePdfText($this->toPdfEncoding($line)) . ") Tj
T*
";
            }
            $stream .= "ET";
            $objects[$pageObj] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 1 0 R >> >> /Contents ' . $contentObj . ' 0 R >>';
            $objects[$contentObj] = '<< /Length ' . strlen($stream) . " >>
stream
" . $stream . "
endstream";
            $pageNum += 2;
        }

        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $catalogNum = $pageNum;
        $objects[$catalogNum] = '<< /Type /Catalog /Pages 2 0 R >>';

        ksort($objects);
        $pdf = "%PDF-1.4
";
        $offsets = [0];
        foreach($objects as $num => $obj) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $num . " 0 obj
" . $obj . "
endobj
";
        }
        $xrefPos = strlen($pdf);
        $pdf .= 'xref' . "
0 " . (count($objects) + 1) . "
";
        $pdf .= sprintf("%010d %05d f 
", 0, 65535);
        for($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d %05d n 
", $offsets[$i], 0);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root ' . $catalogNum . " 0 R >>
startxref
" . $xrefPos . "
%%EOF";
        return $pdf;
    }

    protected function buildSimpleDocx(array $lines) {
        $tmp = tempnam(sys_get_temp_dir(), 'pwna_docx_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $docBody = '';
        foreach($lines as $line) {
            if($line === '') {
                $docBody .= '<w:p/>';
                continue;
            }
            $docBody .= '<w:p><w:r><w:t xml:space="preserve">' . htmlspecialchars($line, ENT_XML1 | ENT_COMPAT, 'UTF-8') . '</w:t></w:r></w:p>';
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $docBody . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/></w:sectPr></w:body></w:document>');
        $zip->close();
        $binary = file_get_contents($tmp);
        @unlink($tmp);
        return $binary === false ? '' : $binary;
    }

    protected function escapePdfText($text) {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }

    protected function toPdfEncoding($text) {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', (string) $text);
        return $converted !== false ? $converted : (string) $text;
    }

    protected function handlePostActions(NativeAnalytics $analytics) {
        $this->session->CSRF->validate();
        $action = $this->input->post('pwna_action');
        if($action === 'save_goal') {
            $analytics->saveGoal($this->input->post->getArray());
            $this->message(__('Goal saved.', __FILE__));
        }
        if($action === 'delete_goal') {
            $analytics->deleteGoal((int) $this->input->post('goal_id'));
            $this->warning(__('Goal deleted.', __FILE__));
        }
        if($action === 'save_funnel') {
            $analytics->saveFunnelSteps((string) $this->input->post('funnel_steps'));
            $this->message(__('Funnel updated.', __FILE__));
        }
        if($action === 'rebuild_today') {
            $day = date('Y-m-d');
            $analytics->rebuildDailyAggregate($day);
            $analytics->rebuildEventDailyAggregate($day);
            $analytics->rebuildGoalDailyAggregate($day);
            $this->message(__("Rebuilt today's aggregate data.", __FILE__));
        }
        if($action === 'rebuild_yesterday') {
            $day = date('Y-m-d', strtotime('-1 day'));
            $analytics->rebuildDailyAggregate($day);
            $analytics->rebuildEventDailyAggregate($day);
            $analytics->rebuildGoalDailyAggregate($day);
            $this->message(__("Rebuilt yesterday's aggregate data.", __FILE__));
        }
        if($action === 'purge_hits') {
            $analytics->purgeOldHits();
            $this->message(__('Old raw hits purged.', __FILE__));
        }
        if($action === 'purge_events') {
            $analytics->purgeOldEvents();
            $this->message(__('Old raw events purged.', __FILE__));
        }
        if($action === 'purge_realtime') {
            $analytics->purgeOldRealtimeSessions();
            $this->message(__('Old realtime sessions purged.', __FILE__));
        }
        if($action === 'cleanup_404s') {
            $removed = $analytics->cleanupResolvable404s();
            if($removed > 0) {
                $this->message(sprintf(__('Cleaned up %d resolvable 404 record(s) — these paths now redirect to valid pages.', __FILE__), $removed));
            } else {
                $this->message(__('No resolvable 404 records found.', __FILE__));
            }
        }
        if($action === 'cleanup_suspicious') {
            $removed = $analytics->cleanupSuspiciousPaths();
            if($removed > 0) {
                $this->message(sprintf(__('Cleaned up %d suspicious probe record(s) from analytics data.', __FILE__), $removed));
            } else {
                $this->message(__('No suspicious probe records found.', __FILE__));
            }
        }
        if($action === 'block_ip') {
            $ipHash = trim((string) $this->input->post('ip_hash'));
            if($ipHash !== '' && preg_match('/^[a-f0-9]{40,128}$/i', $ipHash)) {
                $analytics->addIpToBlocklist('hash:' . $ipHash);
                // Also remove this visitor's data from live sessions so they disappear immediately.
                // The sessions table doesn't store ip_hash, so we bridge through hits via visitor_hash.
                try {
                    $db = $this->wire('database');
                    $vstmt = $db->prepare("SELECT DISTINCT visitor_hash FROM `" . NativeAnalytics::HITS_TABLE . "` WHERE ip_hash = :h");
                    $vstmt->execute([':h' => $ipHash]);
                    $visitors = $vstmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];
                    if($visitors) {
                        $ph = implode(',', array_fill(0, count($visitors), '?'));
                        $del = $db->prepare("DELETE FROM `" . NativeAnalytics::SESSIONS_TABLE . "` WHERE visitor_hash IN ({$ph})");
                        $del->execute($visitors);
                    }
                } catch(\Throwable $e) {}
                $this->message(__('IP blocked. This visitor will no longer be tracked.', __FILE__));
            } else {
                $this->error(__('Invalid IP hash.', __FILE__));
            }
        }
        if($action === 'reset_analytics_data') {
            $analytics->resetAnalyticsData();
            $this->warning(__('All analytics data has been reset.', __FILE__));
        }
        $analytics->clearReportCache();
        // Post/Redirect/Get: a browser refresh must not repeat the action
        // (reset, purge, delete goal, block IP). Notices survive the redirect.
        $this->session->redirect($this->input->url(true));
    }

    /**
     * A tracked path as a link to that page. Only paths of this site are linked:
     * "//host" or anything that is not a plain path stays text.
     */
    protected function pathLink($path) {
        $path = (string) $path;
        $text = NativeAnalytics::h($path);
        if($path === '' || $path[0] !== '/' || preg_match('~^/[/\\\\]|[\x00-\x1f]~', $path)) return $text;
        $root = rtrim((string) $this->wire('config')->urls->root, '/');
        return '<a class="pwna-path-link" href="' . NativeAnalytics::h($root . $path) . '">' . $text . '</a>';
    }

    protected function formatDate(NativeAnalytics $analytics, $value) {
        return $analytics->formatDisplayDate($value);
    }

    protected function formatDateTime(NativeAnalytics $analytics, $value) {
        return $analytics->formatDisplayDateTime($value);
    }

    protected function getRangeMeta(NativeAnalytics $analytics) {
        $selectedRange = (string) $this->input->get('range');
        if($selectedRange === '') $selectedRange = (string) $analytics->dashboardDefaultRange;
        $rangeDays = ['7d' => 7, '30d' => 30, '90d' => 90, '365d' => 365][$selectedRange] ?? 30;
        $fromDate = trim((string) $this->input->get('from_date'));
        $toDate = trim((string) $this->input->get('to_date'));
        $custom = ($fromDate !== '' || $toDate !== '');
        $rangeSpec = $custom ? $analytics->getDateRangeBetween($fromDate, $toDate, $rangeDays) : $analytics->getDateRangeForDays($rangeDays);
        $label = $custom ? $analytics->formatDisplayRange($rangeSpec) : sprintf(__('Last %d days', __FILE__), $rangeDays);
        return [
            'selectedRange' => $selectedRange,
            'rangeDays' => $rangeDays,
            'fromDate' => $custom ? $rangeSpec['start_date'] : '',
            'toDate' => $custom ? $rangeSpec['end_date'] : '',
            'rangeSpec' => $rangeSpec,
            'label' => $label,
        ];
    }

protected function renderBrandHeader(NativeAnalytics $analytics) {
    $version = 'v' . NativeAnalytics::VERSION;
    $sponsorUrl = 'https://github.com/sponsors/Roychgod';
    $settingsUrl = $this->wire('config')->urls->admin . 'module/edit?name=NativeAnalytics';
    $canManageModules = $this->user->isSuperuser() || $this->user->hasPermission('module-admin');
    $out = '<section class="pwna-brand pwna-panel">';
    $out .= '<div class="pwna-brand-title">';
    $out .= '<i class="fa fa-bar-chart pwna-brand-icon" aria-hidden="true"></i>';
    $out .= ('<span>' . __('NativeAnalytics', __FILE__) . '</span>');
    $out .= '<span class="pwna-brand-version">' . NativeAnalytics::h($version) . '</span>';
    $out .= '<a class="pwna-donate-btn pwna-sponsor-btn" href="' . NativeAnalytics::h($sponsorUrl) . ('" target="_blank" rel="noopener noreferrer" title="Support NativeAnalytics development on GitHub Sponsors"><span aria-hidden="true">&#9829;</span> ' . __('Sponsor', __FILE__) . '</a>');
    $out .= '</div>';
    if($canManageModules) {
        $out .= '<div class="pwna-brand-actions">';
        $out .= '<a class="pwna-settings-btn" href="' . NativeAnalytics::h($settingsUrl) . ('" title="Open NativeAnalytics module settings"><i class="fa fa-cog" aria-hidden="true"></i><span>' . __('Module settings', __FILE__) . '</span></a>');
        $out .= '</div>';
    }
    $out .= '</section>';
    return $out;
}

protected function renderInlineCssFallback() {
    $file = __DIR__ . '/assets/admin.css';
    if(!is_file($file) || !is_readable($file)) return '';
    $css = (string) file_get_contents($file);
    if($css === '') return '';
    $css = preg_replace('!\/\*.*?\*\/!s', '', $css);
    $css = preg_replace('/\s+/', ' ', $css);
    return '<style>' . trim($css) . '</style>';
}


    /**
     * A number in HTML. The script shows it in the number format of the browser,
     * the same way as the live counters; without script it stays as written here.
     */
    protected function num($value, $decimals = 0) {
        $decimals = max(0, (int) $decimals);
        $value = round((float) $value, $decimals);
        return '<span data-pwna-number="' . NativeAnalytics::h(number_format($value, $decimals, '.', '') . '|' . $decimals) . '">' . number_format($value, $decimals) . '</span>';
    }

    /**
     * Same, with one decimal only when there is one (37.5, but 100).
     */
    protected function numTrim($value) {
        $value = round((float) $value, 1);
        return $this->num($value, floor($value) == $value ? 0 : 1);
    }

    protected function renderHealthPanel(array $health) {
        $rows = [
            [ __('Module folder', __FILE__), NativeAnalytics::h((string) ($health['module_dir'] ?? ''))],
            [ __('Raw hits rows', __FILE__), '<span id="pwna-health-hits">' . $this->num((int) ($health['hits_count'] ?? 0)) . '</span>'],
            [ __('Realtime sessions rows', __FILE__), '<span id="pwna-health-sessions">' . $this->num((int) ($health['sessions_count'] ?? 0)) . '</span>'],
            [ __('Daily aggregate rows', __FILE__), '<span id="pwna-health-daily">' . $this->num((int) ($health['daily_count'] ?? 0)) . '</span>'],
            [ __('Tracked events rows', __FILE__), '<span id="pwna-health-events">' . $this->num((int) ($health['events_count'] ?? 0)) . '</span>'],
            [ __('Event aggregate rows', __FILE__), $this->num((int) ($health['event_daily_count'] ?? 0))],
            [ __('Configured goals', __FILE__), $this->num((int) ($health['goals_count'] ?? 0))],
            [ __('Goal aggregate rows', __FILE__), $this->num((int) ($health['goal_daily_count'] ?? 0))],
            [ __('Last raw hit', __FILE__), '<span id="pwna-health-last-hit">' . NativeAnalytics::h((string) (($health['last_hit_at'] ?? '') ?: '—')) . '</span>'],
            [ __('Last realtime session', __FILE__), '<span id="pwna-health-last-session">' . NativeAnalytics::h((string) (($health['last_session_at'] ?? '') ?: '—')) . '</span>'],
            [ __('Last tracked event', __FILE__), '<span id="pwna-health-last-event">' . NativeAnalytics::h((string) (($health['last_event_at'] ?? '') ?: '—')) . '</span>'],
        ];
        return $this->renderSimpleTable(__('Diagnostics', __FILE__), [
            __('Check', __FILE__),
            __('Value', __FILE__)], $rows);
    }

protected function renderToolbar(array $rangeMeta, $pageId, $template, array $templates, $activeTab = 'overview') {
    $params = [
        'range' => $rangeMeta['selectedRange'],
        'from_date' => $rangeMeta['fromDate'],
        'to_date' => $rangeMeta['toDate'],
        'tab' => $activeTab,
    ];
    $engagementView = $activeTab === 'engagement' ? $this->getEngagementView() : 'metrics';
    if($activeTab === 'engagement' && $engagementView !== 'metrics') $params['engage_view'] = $engagementView;
    if($pageId > 0) $params['page_id'] = (int) $pageId;
    if($template !== '') $params['template'] = $template;
    $csvUrl = './export/?' . http_build_query($params);
    $pdfUrl = './pdf/?' . http_build_query($params);
    $docxUrl = './docx/?' . http_build_query($params);

    $out = '<form class="pwna-toolbar pwna-panel pwna-toolbar-panel" method="get">';
    $out .= $this->renderHelpIcon(__('The From and To fields override the quick range dropdown for the main analytics view.', __FILE__),
        __('Overview filters help', __FILE__), 'pwna-help-tip-corner pwna-help-tip-panel-corner');
    $out .= '<input type="hidden" name="tab" value="' . NativeAnalytics::h($activeTab) . '">';
    if($activeTab === 'engagement') {
        $out .= '<input type="hidden" name="engage_view" value="' . NativeAnalytics::h($engagementView) . '" data-pwna-engage-input="1">';
    }
    $out .= '<div class="pwna-toolbar-main">';
    $out .= '<div class="pwna-toolbar-left">';
    $out .= ('<label>' . __('Quick range', __FILE__) . ' <select name="range">');
    foreach($this->getRangeOptions() as $value => $label) {
        $out .= '<option value="' . NativeAnalytics::h($value) . '"' . ($rangeMeta['selectedRange'] === $value ? ' selected' : '') . '>' . NativeAnalytics::h($label) . '</option>';
    }
    $out .= '</select></label>';
    $out .= ('<label>' . __('From', __FILE__) . ' <input type="date" name="from_date" value="') . NativeAnalytics::h($rangeMeta['fromDate']) . '"></label>';
    $out .= ('<label>' . __('To', __FILE__) . ' <input type="date" name="to_date" value="') . NativeAnalytics::h($rangeMeta['toDate']) . '"></label>';
    $out .= ('<label>' . __('Page ID', __FILE__) . ' <input type="number" min="1" name="page_id" value="') . ($pageId > 0 ? (int) $pageId : '') . '"></label>';
    $out .= ('<label class="pwna-pagefinder-label">' . __('Find page', __FILE__) . ' <input type="search" class="pwna-pagefinder" data-pwna-page-search="./page-search/" data-pwna-page-target="page_id" placeholder="' .
        NativeAnalytics::h(__('Title, path or ID', __FILE__)) . '" autocomplete="off"></label>');
    $out .= ('<label>' . __('Template', __FILE__) . ' <select name="template"><option value="">' .
        __('All templates', __FILE__) . '</option>');
    foreach($templates as $row) {
        $value = $row['label'];
        $out .= '<option value="' . NativeAnalytics::h($value) . '"' . ($template === $value ? ' selected' : '') . '>' . NativeAnalytics::h($value) . ' (' . (int) $row['views'] . ')</option>';
    }
    $out .= '</select></label>';
    $out .= ('<button class="ui-button" type="submit">' . __('Apply', __FILE__) . '</button></div>');
    $out .= '<div class="pwna-toolbar-right"><div class="pwna-export-actions">';
    $out .= ('<button class="pwna-secondary-btn pwna-refresh-btn" type="submit" name="pwna_fresh" value="1">' . __('Refresh now', __FILE__) . '</button>');
    $ddId = 'pwna-export-dd-' . $this->sanitizer->name($activeTab);
    $menuId = $ddId . '-menu';
    $out .= '<div class="pwna-export-dropdown" id="' . $ddId . '">';
    $out .= '<button type="button" class="pwna-secondary-btn pwna-export-dropdown-btn" aria-haspopup="true" aria-expanded="false" aria-controls="' . $menuId . ('">' . __('Export', __FILE__) . '</button>');
    $out .= '<div class="pwna-export-dropdown-menu" id="' . $menuId . '" role="menu">';
    $out .= ('<span class="pwna-export-dropdown-label">' . __('Full report', __FILE__) . '</span>');
    $out .= '<a href="' . NativeAnalytics::h($pdfUrl) . ('" role="menuitem">' . __('Export PDF (all data)', __FILE__) . '</a>');
    $out .= '<a href="' . NativeAnalytics::h($docxUrl) . ('" role="menuitem">' . __('Export DOCX (all data)', __FILE__) . '</a>');
    $out .= '<div class="pwna-export-dropdown-divider"></div>';
    $out .= ('<span class="pwna-export-dropdown-label">' . __('CSV by section', __FILE__) . '</span>');
    $out .= '<a href="' . NativeAnalytics::h($csvUrl) . ('" role="menuitem">' . __('Pages CSV', __FILE__) . '</a>');
    $out .= '<a href="' . NativeAnalytics::h($csvUrl . '&export_type=referrers') . ('" role="menuitem">' . __('Referrers CSV', __FILE__) . '</a>');
    $out .= '<a href="' . NativeAnalytics::h($csvUrl . '&export_type=404s') . ('" role="menuitem">' . __('404 pages CSV', __FILE__) . '</a>');
    $out .= '<a href="' . NativeAnalytics::h($csvUrl . '&export_type=events') . ('" role="menuitem">' . __('Events CSV', __FILE__) . '</a>');
    $out .= '</div></div>';
    $out .= '</div></div>';
    $out .= '</div>';
    $out .= '<div class="pwna-toolbar-meta">';
    $rangeNote = sprintf(__('Range: %s', __FILE__), NativeAnalytics::h($rangeMeta['label']));
    try {
        $analytics = $this->modules->get('NativeAnalytics');
        $boundary = $analytics ? (string) $analytics->getAggregateBoundaryDay() : '';
        if($boundary !== '' && !empty($rangeMeta['rangeSpec']) && $analytics->rangeUsesAggregates($rangeMeta['rangeSpec'])) {
            $rangeNote .= ' · ' . sprintf(__('Days up to %s are older than the raw data retention and come from daily aggregates (visitors and sessions are added up per day). Landing/exit pages, session quality, campaigns and 404 paths cover the newer days only; so do reports filtered by page or template in Sources and System.', __FILE__), NativeAnalytics::h($analytics->formatDisplayDate($boundary)));
        }
    } catch(\Throwable $e) {
    }
    $out .= '<div class="pwna-toolbar-status"><span class="pwna-note">' . $rangeNote . '</span>' . $this->renderDataNote() . '</div>';
    $out .= '</div>';
    $out .= '</form>';
    return $out;
}

protected function renderCompareToolbar(array $rangeMeta, array $compareMeta, $pageId, $template, array $templates) {
    $params = [
        'range' => $rangeMeta['selectedRange'],
        'from_date' => $rangeMeta['fromDate'],
        'to_date' => $rangeMeta['toDate'],
        'tab' => 'compare',
        'compare' => $compareMeta['selected'],
    ];
    if($pageId > 0) $params['page_id'] = (int) $pageId;
    if($template !== '') $params['template'] = $template;
    $csvUrl = './export/?' . http_build_query($params);
    $pdfUrl = './pdf/?' . http_build_query($params);
    $docxUrl = './docx/?' . http_build_query($params);

    $out = '<form class="pwna-toolbar pwna-panel pwna-toolbar-panel" method="get">';
    $out .= $this->renderHelpIcon(__('Quick compare buttons apply ready-made period pairs. Use From and To only when you want a custom main period, then choose how it should be compared.', __FILE__),
        __('Compare help', __FILE__), 'pwna-help-tip-corner pwna-help-tip-panel-corner');
    $out .= '<input type="hidden" name="tab" value="compare">';
    $out .= '<input type="hidden" name="range" value="' . NativeAnalytics::h($rangeMeta['selectedRange']) . '">';
    $out .= '<div class="pwna-toolbar-main">';
    $out .= '<div class="pwna-toolbar-left">';
    $out .= ('<label>' . __('From', __FILE__) . ' <input type="date" name="from_date" value="') . NativeAnalytics::h($rangeMeta['fromDate']) . '"></label>';
    $out .= ('<label>' . __('To', __FILE__) . ' <input type="date" name="to_date" value="') . NativeAnalytics::h($rangeMeta['toDate']) . '"></label>';
    $out .= ('<label>' . __('Compare against', __FILE__) . ' <select name="compare">');
    foreach(['previous_period' => __('Previous period', __FILE__), 'previous_year' =>
        __('Same period last year', __FILE__), 'none' =>
        __('No comparison', __FILE__)] as $value => $label) {
        $out .= '<option value="' . NativeAnalytics::h($value) . '"' . ($compareMeta['selected'] === $value ? ' selected' : '') . '>' . NativeAnalytics::h($label) . '</option>';
    }
    $out .= '</select></label>';
    $out .= ('<label>' . __('Page ID', __FILE__) . ' <input type="number" min="1" name="page_id" value="') . ($pageId > 0 ? (int) $pageId : '') . '"></label>';
    $out .= ('<label class="pwna-pagefinder-label">' . __('Find page', __FILE__) . ' <input type="search" class="pwna-pagefinder" data-pwna-page-search="./page-search/" data-pwna-page-target="page_id" placeholder="' .
        NativeAnalytics::h(__('Title, path or ID', __FILE__)) . '" autocomplete="off"></label>');
    $out .= ('<label>' . __('Template', __FILE__) . ' <select name="template"><option value="">' .
        __('All templates', __FILE__) . '</option>');
    foreach($templates as $row) {
        $value = $row['label'];
        $out .= '<option value="' . NativeAnalytics::h($value) . '"' . ($template === $value ? ' selected' : '') . '>' . NativeAnalytics::h($value) . ' (' . (int) $row['views'] . ')</option>';
    }
    $out .= '</select></label>';
    $out .= ('<button class="ui-button" type="submit">' . __('Apply comparison', __FILE__) . '</button></div>');
    $out .= '<div class="pwna-toolbar-right"><div class="pwna-export-actions">';
    $out .= ('<button class="pwna-secondary-btn pwna-refresh-btn" type="submit" name="pwna_fresh" value="1">' . __('Refresh now', __FILE__) . '</button>');
    $out .= '<div class="pwna-export-dropdown" id="pwna-export-dd-compare">';
    $out .= ('<button type="button" class="pwna-secondary-btn pwna-export-dropdown-btn" aria-haspopup="true" aria-expanded="false" aria-controls="pwna-export-dd-compare-menu">' . __('Export', __FILE__) . '</button>');
    $out .= '<div class="pwna-export-dropdown-menu" id="pwna-export-dd-compare-menu" role="menu">';
    $out .= ('<span class="pwna-export-dropdown-label">' . __('Full report', __FILE__) . '</span>');
    $out .= '<a href="' . NativeAnalytics::h($pdfUrl) . ('" role="menuitem">' . __('Export PDF (all data)', __FILE__) . '</a>');
    $out .= '<a href="' . NativeAnalytics::h($docxUrl) . ('" role="menuitem">' . __('Export DOCX (all data)', __FILE__) . '</a>');
    $out .= '<div class="pwna-export-dropdown-divider"></div>';
    $out .= ('<span class="pwna-export-dropdown-label">' . __('CSV by section', __FILE__) . '</span>');
    $out .= '<a href="' . NativeAnalytics::h($csvUrl) . ('" role="menuitem">' . __('Pages CSV', __FILE__) . '</a>');
    $out .= '</div></div>';
    $out .= '</div></div>';
    $out .= '</div>';
    $out .= '<div class="pwna-toolbar-meta">';
    $out .= '<div class="pwna-toolbar-status">';
    $out .= ('<span class="pwna-note">' . __('Selected period:', __FILE__) . ' ') . NativeAnalytics::h($rangeMeta['label']) . '</span>';
    if($compareMeta['enabled']) {
        $out .= ('<span class="pwna-note">' . __('Compared with:', __FILE__) . ' ') . NativeAnalytics::h($compareMeta['label']) . '</span>';
    }
    $out .= '</div>';
    $out .= '<div class="pwna-export-actions">';
    $out .= '</div>';
    $out .= '<div class="pwna-quick-links">';
    $out .= ('<span class="pwna-quick-links-label">' . __('Quick compare', __FILE__) . '</span>');
    foreach($this->getCompareQuickPresets($pageId, $template) as $preset) {
        $out .= '<a class="ui-button pwna-quick-link" href="./?' . NativeAnalytics::h(http_build_query($preset['params'])) . '">' . NativeAnalytics::h($preset['label']) . '</a>';
    }
    $out .= '</div>';
    $out .= '</div>';
    $out .= '</form>';
    return $out;
}

protected function getRangeOptions($includeShort = true) {
    $options = [
        '30d' => __('Last 30 days', __FILE__),
        '90d' => __('Last 90 days', __FILE__),
        '365d' => __('Last 365 days', __FILE__),
    ];
    if($includeShort) {
        $options = ['7d' => __('Last 7 days', __FILE__)] + $options;
    }
    return $options;
}

protected function getCompareQuickPresets($pageId = 0, $template = '') {
    $today = date('Y-m-d');
    $presets = [];

    $items = [
        [
            'label' => __('Last 7 vs previous 7', __FILE__),
            'params' => [
                'tab' => 'compare',
                'range' => '30d',
                'from_date' => date('Y-m-d', strtotime('-6 days')),
                'to_date' => $today,
                'compare' => 'previous_period',
            ],
        ],
        [
            'label' => __('Last 30 vs previous 30', __FILE__),
            'params' => [
                'tab' => 'compare',
                'range' => '30d',
                'from_date' => date('Y-m-d', strtotime('-29 days')),
                'to_date' => $today,
                'compare' => 'previous_period',
            ],
        ],
        [
            'label' => __('Month to date vs previous period', __FILE__),
            'params' => [
                'tab' => 'compare',
                'range' => '30d',
                'from_date' => date('Y-m-01'),
                'to_date' => $today,
                'compare' => 'previous_period',
            ],
        ],
        [
            'label' => __('Year to date vs last year', __FILE__),
            'params' => [
                'tab' => 'compare',
                'range' => '365d',
                'from_date' => date('Y-01-01'),
                'to_date' => $today,
                'compare' => 'previous_year',
            ],
        ],
    ];

    foreach($items as $item) {
        if($pageId > 0) $item['params']['page_id'] = (int) $pageId;
        if($template !== '') $item['params']['template'] = (string) $template;
        $presets[] = $item;
    }

    return $presets;
}

protected function getEngagementView() {
    $view = $this->sanitizer->name((string) $this->input->get('engage_view'));
    if(!in_array($view, ['metrics', 'helper'], true)) $view = 'metrics';
    return $view;
}

protected function renderWireTab($id, $title, $content, $isActive = false, $extraClass = '') {
    $classes = trim('WireTab pwna-wiretab ' . (string) $extraClass . ($isActive ? ' pwna-wiretab-initial' : ''));
    return '<div class="' . NativeAnalytics::h($classes) . '" id="' . NativeAnalytics::h($id) . '" title="' . NativeAnalytics::h($title) . '">' . $content . '</div>';
}

protected function renderWireTabsScript($activeTab, $engagementView) {
    $labels = $this->getTabLabels();
    $payload = [
        'initialSlug' => in_array($activeTab, array_keys($labels), true) ? $activeTab : 'overview',
        'hasExplicitMainTab' => $this->input->get('tab') ? true : false,
        'storageKey' => 'pwna:main-tab',
        'labels' => array_map(['\\ProcessWire\\NativeAnalytics', 'plain'], $labels),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    if($json === false) $json = '{}';
    $nonceAttr = $this->getScriptNonceAttribute();
    $script = <<<'HTML'
<script__PWNA_NONCE__>
(function($){
  function revealTabs(){
    var el = document.getElementById('pwna-wiretabs');
    if(el && el.classList) el.classList.remove('pwna-tabs-booting');
  }
  if(!$){ revealTabs(); return; }
  function getStore(){
    try { return window.sessionStorage; } catch(e) { return null; }
  }
  function readStored(key) {
    var store = getStore();
    if(!store || !key) return '';
    try { return String(store.getItem(key) || ''); } catch(e) { return ''; }
  }
  function writeStored(key, value) {
    var store = getStore();
    if(!store || !key) return;
    try { store.setItem(key, String(value || '')); } catch(e) {}
  }
  function readUrlParam(name) {
    try { return new URL(window.location.href).searchParams.get(name) || ''; } catch(e) { return ''; }
  }
  function updateUrlParam(name, value) {
    if(!window.history || !window.history.replaceState) return;
    try {
      var url = new URL(window.location.href);
      if(value) url.searchParams.set(name, value);
      else url.searchParams.delete(name);
      window.history.replaceState({}, document.title, url.toString());
    } catch(e) {}
  }
  function normLabel(s) {
    return $.trim(String(s || '')).replace(/\s+/g, ' ').toLowerCase();
  }
  function slugFromLabel(cfg, label) {
    var labels = (cfg && cfg.labels) || {};
    var target = normLabel(label);
    if(!target) return '';
    // Exact (normalized) match first.
    for(var key in labels) {
      if(Object.prototype.hasOwnProperty.call(labels, key) && normLabel(labels[key]) === target) return key;
    }
    // Fall back to substring match, so an icon glyph, badge, or extra markup
    // inside the tab anchor (common with WireTabs / admin themes) still maps
    // to the right slug instead of returning '' and breaking tab tracking.
    for(var key2 in labels) {
      if(!Object.prototype.hasOwnProperty.call(labels, key2)) continue;
      var lab = normLabel(labels[key2]);
      if(lab && (target.indexOf(lab) !== -1 || lab.indexOf(target) !== -1)) return key2;
    }
    return '';
  }
  function getNavAnchors(rootSelector, cfg) {
    var $root = $(rootSelector);
    if(!$root.length) return $();
    return $root.find('ul.WireTabs a, ul.ui-tabs-nav a, .WireTabsNav a').filter(function(){
      return !!slugFromLabel(cfg, $(this).text());
    });
  }
  function activateBySlug(rootSelector, cfg, slug) {
    if(!slug || !cfg.labels || !cfg.labels[slug]) return;
    var label = cfg.labels[slug];
    var tryActivate = function() {
      var $links = getNavAnchors(rootSelector, cfg);
      if(!$links.length) return false;
      var $link = $links.filter(function(){
        return slugFromLabel(cfg, $(this).text()) === slug;
      }).first();
      if(!$link.length) return false;
      $link.trigger('click');
      return true;
    };
    if(!tryActivate()) {
      setTimeout(tryActivate, 50);
      setTimeout(tryActivate, 150);
      setTimeout(tryActivate, 300);
    }
  }
  function panelIdForSlug(cfg, slug) {
    var $links = getNavAnchors('#pwna-wiretabs', cfg);
    var $link = $links.filter(function(){
      return slugFromLabel(cfg, $(this).text()) === slug;
    }).first();
    if(!$link.length) return '';
    var href = String($link.attr('href') || '');
    return href.charAt(0) === '#' ? href.slice(1) : '';
  }
  function revealWhenActive(cfg, slug, attempts) {
    var id = panelIdForSlug(cfg, slug);
    var panel = id ? document.getElementById(id) : null;
    var panels = document.querySelectorAll('#pwna-wiretabs .pw-wiretabs-item, #pwna-wiretabs .WireTab');
    var visible = 0, requestedVisible = false, i;
    for(i = 0; i < panels.length; i++) {
      if(getComputedStyle(panels[i]).display !== 'none') {
        visible++;
        if(panels[i] === panel) requestedVisible = true;
      }
    }
    if(panel && requestedVisible && visible === 1) { revealTabs(); return; }
    if(attempts <= 0) { revealTabs(); return; }
    setTimeout(function(){ revealWhenActive(cfg, slug, attempts - 1); }, 30);
  }
  function writeTabState(cfg, slug) {
    var label = (cfg.labels && cfg.labels[slug]) ? cfg.labels[slug] : 'Overview';
    writeStored(cfg.storageKey, label);
    updateUrlParam('tab', slug);
    if(slug !== 'engagement') updateUrlParam('engage_view', '');
  }
  $(document).ready(function(){
    var cfg = __PWNA_JSON__ || {};
    var explicit = readUrlParam('tab');
    var preferredSlug = (explicit && cfg.labels && cfg.labels[explicit]) ? explicit : '';
    if(!preferredSlug && !cfg.hasExplicitMainTab) {
      var storedLabel = readStored(cfg.storageKey);
      var storedSlug = slugFromLabel(cfg, storedLabel);
      if(storedSlug) preferredSlug = storedSlug;
    }
    if(!preferredSlug) preferredSlug = cfg.initialSlug || 'overview';

    function openTab(slug){ if(window.PWNA_openTab) window.PWNA_openTab(slug); }
    activateBySlug('#pwna-wiretabs', cfg, preferredSlug);
    revealWhenActive(cfg, preferredSlug, 50);
    openTab(preferredSlug);

    // Gate URL writes until after the initial WireTabs widget-creation fires.
    // jQuery UI fires tabsactivate once during init for the default tab — we
    // must not write that to the URL before activateBySlug switches to the
    // URL-requested tab.
    var initialTabActivated = false;
    var initTimer = setTimeout(function(){ initialTabActivated = true; }, 2000);

    // Primary URL-sync: jQuery UI's tabsactivate fires AFTER the new tab is
    // fully active and exposes ui.newTab directly — no DOM-polling race.
    $('#pwna-wiretabs').on('tabsactivate', function(event, ui){
      var $a = ui.newTab ? ui.newTab.find('a').first() : $();
      var slug = slugFromLabel(cfg, $a.text());
      if(!slug) return;
      if(!initialTabActivated) {
        // The URL-requested tab just activated — open the gate.
        if(slug === preferredSlug) {
          initialTabActivated = true;
          clearTimeout(initTimer);
          revealTabs();
        }
        return;
      }
      writeTabState(cfg, slug);
      openTab(slug);
    });

    // Defensive fallback for non-jQuery-UI implementations: filter to real
    // user events only (event.originalEvent is undefined for .trigger() calls,
    // which covers WireTabs init clicks and activateBySlug's own trigger).
    function bindNav() {
      var $links = getNavAnchors('#pwna-wiretabs', cfg);
      if(!$links.length) return false;
      $links.each(function(){
        var $link = $(this);
        if($link.data('pwnaTabBound')) return;
        $link.data('pwnaTabBound', 1);
        $link.on('click', function(e){
          if(!e.originalEvent) return; // programmatic click — ignore
          var clickedSlug = slugFromLabel(cfg, $link.text()) || preferredSlug || 'overview';
          writeTabState(cfg, clickedSlug);
          openTab(clickedSlug);
        });
      });
      return true;
    }

    if(!bindNav()) {
      setTimeout(bindNav, 80);
      setTimeout(bindNav, 180);
      setTimeout(bindNav, 320);
    }
  });
})(window.jQuery);
</script>
HTML;
    return str_replace(['__PWNA_NONCE__', '__PWNA_JSON__'], [$nonceAttr, $json], $script);
}


protected function renderEngagementSubnav($activeView) {
    $items = [
        'metrics' => __('Engagement data', __FILE__),
        'helper' => __('Tracking helper', __FILE__),
    ];
    $out = '<div class="pwna-subtabs-wrap"><nav class="pwna-subtabs" aria-label="Engagement sections">';
    foreach($items as $key => $label) {
        $class = 'pwna-subtab' . ($activeView === $key ? ' is-active' : '');
        $pressed = $activeView === $key ? 'true' : 'false';
        $out .= '<button type="button" class="' . $class . '" data-pwna-engage-switch="' . NativeAnalytics::h($key) . '" aria-pressed="' . $pressed . '">' . NativeAnalytics::h($label) . '</button>';
    }
    $out .= '</nav></div>';
    return $out;
}

protected function renderEngagementPanels($metricsContent, $helperContent, $activeView = 'metrics') {
    $metricsHidden = $activeView === 'helper' ? ' hidden' : '';
    $helperHidden = $activeView === 'helper' ? '' : ' hidden';
    $out = '<div class="pwna-engagement-panels">';
    $out .= '<div class="pwna-engagement-panel" data-pwna-engage-panel="metrics"' . $metricsHidden . '>' . $metricsContent . '</div>';
    $out .= '<div class="pwna-engagement-panel" data-pwna-engage-panel="helper"' . $helperHidden . '>' . $helperContent . '</div>';
    $out .= '</div>';
    return $out;
}

public function ___getTabLabels() {
    return [
        'overview' => __('Overview', __FILE__),
        'engagement' => __('Engagement', __FILE__),
        'goals' => __('Goals', __FILE__),
        'funnel' => __('Funnel', __FILE__),
        'compare' => __('Compare', __FILE__),
        'sources' => __('Sources', __FILE__),
        'content' => __('Content', __FILE__),
        'tech' => __('System', __FILE__),
    ];
}

public function ___getTabs(array $tabs) {
    return $tabs;
}

protected function getActiveTab() {
    $labels = $this->getTabLabels();
    $tab = $this->sanitizer->name((string) $this->input->get('tab'));
    if(!isset($labels[$tab])) $tab = 'overview';
    return $tab;
}

protected function getCompareMeta(NativeAnalytics $analytics, array $rangeMeta) {
    $selected = (string) $this->input->get('compare');
    if(!in_array($selected, ['none', 'previous_period', 'previous_year'], true)) $selected = 'previous_period';
    if($selected === 'none') {
        return ['selected' => 'none', 'enabled' => false, 'rangeSpec' => [], 'label' => __('No comparison', __FILE__)];
    }
    $current = $rangeMeta['rangeSpec'];
    $startTs = strtotime((string) $current['start_date']);
    $endTs = strtotime((string) $current['end_date']);
    $days = (int) floor(($endTs - $startTs) / 86400) + 1;
    if($selected === 'previous_year') {
        $compare = $analytics->getDateRangeBetween(date('Y-m-d', strtotime('-1 year', $startTs)), date('Y-m-d', strtotime('-1 year', $endTs)), $days);
        $label = sprintf(__('%s (same period last year)', __FILE__), $analytics->formatDisplayRange($compare));
        return ['selected' => $selected, 'enabled' => true, 'rangeSpec' => $compare, 'label' => $label];
    }
    $compareEndTs = strtotime('-1 day', $startTs);
    $compareStartTs = strtotime('-' . max(0, $days - 1) . ' days', $compareEndTs);
    $compare = $analytics->getDateRangeBetween(date('Y-m-d', $compareStartTs), date('Y-m-d', $compareEndTs), $days);
    $label = sprintf(__('%s (previous period)', __FILE__), $analytics->formatDisplayRange($compare));
    return ['selected' => $selected, 'enabled' => true, 'rangeSpec' => $compare, 'label' => $label];
}

protected function renderTabNav($activeTab, array $rangeMeta, $pageId, $template, $selectedCompare) {
    $tabs = $this->getTabLabels();
    $out = '<ul class="WireTabs">';
    foreach($tabs as $key => $label) {
        $params = ['tab' => $key, 'range' => $rangeMeta['selectedRange'], 'from_date' => $rangeMeta['fromDate'], 'to_date' => $rangeMeta['toDate']];
        if($pageId > 0) $params['page_id'] = (int) $pageId;
        if($template !== '') $params['template'] = $template;
        if($key === 'compare') $params['compare'] = $selectedCompare;
        if($key === 'engagement') $params['engage_view'] = $this->getEngagementView();
        $liClass = $activeTab === $key ? ' class="uk-active"' : '';
        $out .= '<li' . $liClass . '><a href="?' . http_build_query($params) . '">' . NativeAnalytics::h($label) . '</a></li>';
    }
    $out .= '</ul>';
    return $out;
}


protected function renderGoalsIntroPanel() {
    $out = '<div class="pwna-panel pwna-goals-intro-panel">';
    $out .= '<div class="pwna-goals-intro-main">';
    $out .= ('<h2>' . __('Goals turn tracked actions into conversions', __FILE__) . '</h2>');
    $out .= ('<p class="pwna-note">' . __('Use Goals when a normal page view or engagement event means business value: a submitted form, a booking button click, a downloaded price list, a phone/email click, or a visit to a thank-you page.', __FILE__) . '</p>');
    $out .= '</div>';
    $out .= '<div class="pwna-goal-steps">';
    $out .= ('<div><strong>1</strong><span>' . __('Choose an event or page rule', __FILE__) . '</span></div>');
    $out .= ('<div><strong>2</strong><span>' . __('NativeAnalytics counts matching conversions', __FILE__) . '</span></div>');
    $out .= ('<div><strong>3</strong><span>' . __('Rate = conversions / sessions or visitors', __FILE__) . '</span></div>');
    $out .= '</div>';
    $out .= '</div>';
    return $out;
}

protected function renderGoalQuickGuidePanel() {
    $out = '<div class="pwna-panel pwna-goal-guide-panel">';
    $out .= ('<h2>' . __('Goal examples', __FILE__) . '</h2>');
    $out .= ('<p class="pwna-note">' . __('Start with one or two important conversions. You can always add more later.', __FILE__) . '</p>');
    $out .= '<div class="pwna-goal-example-list">';
    $out .= ('<div class="pwna-goal-example"><strong>' . __('Contact form conversion', __FILE__) . '</strong><span>' .
        __('Goal type: Event based', __FILE__) . '<br>' .
        __('Event group:', __FILE__) . ' <code>form</code><br>' .
        __('Event name:', __FILE__) . ' <code>form_submit</code></span></div>');
    $out .= ('<div class="pwna-goal-example"><strong>' . __('Important CTA click', __FILE__) . '</strong><span>' .
        __('Goal type: Event based', __FILE__) . '<br>' .
        __('Event group:', __FILE__) . ' <code>lead</code>, <code>custom</code><br>' .
        __('Event name:', __FILE__) . ' <code>data-pwna-event</code></span></div>');
    $out .= ('<div class="pwna-goal-example"><strong>' . __('Thank-you page', __FILE__) . '</strong><span>' .
        __('Goal type: Page/path based', __FILE__) . '<br>' .
        __('Page/path contains:', __FILE__) . ' <code>/thank-you/</code>, <code>/thanks/</code> ' .
        __('or your confirmation page path', __FILE__) . '</span></div>');
    $out .= '</div>';
    $out .= '</div>';
    return $out;
}

protected function buildGoalSuggestions(array $topEvents, array $topEventTargets, array $pages, array $landing) {
    $suggestions = [
        'groups' => [],
        'names' => [],
        'labels' => [],
        'targets' => [],
        'paths' => [],
        'events' => [],
        'pages' => [],
    ];

    foreach($topEvents as $row) {
        $group = (string) ($row['event_group'] ?? '');
        $name = (string) ($row['event_name'] ?? '');
        $label = (string) ($row['event_label'] ?? '');
        $target = (string) ($row['event_target'] ?? '');
        $events = (int) ($row['events'] ?? 0);
        $this->addUniqueSuggestion($suggestions['groups'], $group);
        $this->addUniqueSuggestion($suggestions['names'], $name);
        $this->addUniqueSuggestion($suggestions['labels'], $label);
        $this->addUniqueSuggestion($suggestions['targets'], $target);
        if($group !== '' || $name !== '') {
            $key = md5($group . '|' . $name . '|' . $label . '|' . $target);
            if(!isset($suggestions['events'][$key])) {
                $title = trim(($label !== '' ? $label : $name) . ' — ' . trim($group . ' / ' . $name, ' /'));
                if($events > 0) $title .= ' (' . number_format($events) . ')';
                $suggestions['events'][$key] = [
                    'title' => $title,
                    'event_group' => $group,
                    'event_name' => $name,
                    'event_label' => $label,
                    'event_target' => $target,
                ];
            }
        }
    }

    foreach($topEventTargets as $row) {
        $this->addUniqueSuggestion($suggestions['groups'], (string) ($row['event_group'] ?? ''));
        $this->addUniqueSuggestion($suggestions['targets'], (string) ($row['event_target'] ?? ''));
    }

    foreach(array_merge($pages, $landing) as $row) {
        $path = (string) ($row['path'] ?? '');
        if($path === '') continue;
        $label = (string) ($row['page_title'] ?? '');
        if($label === '') $label = $path;
        else $label .= ' (' . $path . ')';
        $this->addUniqueSuggestion($suggestions['paths'], $path, $label);
        if(!isset($suggestions['pages'][$path])) {
            $suggestions['pages'][$path] = ['path' => $path, 'label' => $label];
        }
    }

    foreach(['groups', 'names', 'labels', 'targets', 'paths'] as $key) {
        $suggestions[$key] = array_slice($suggestions[$key], 0, 40, true);
    }
    $suggestions['events'] = array_slice($suggestions['events'], 0, 40, true);
    $suggestions['pages'] = array_slice($suggestions['pages'], 0, 40, true);
    return $suggestions;
}

protected function addUniqueSuggestion(array &$list, $value, $label = '') {
    $value = trim(strip_tags((string) $value));
    if($value === '') return;
    if(!isset($list[$value])) $list[$value] = trim(strip_tags((string) $label)) ?: $value;
}

protected function renderGoalCards(array $goals) {
    $active = 0;
    $conversions = 0;
    $sessions = 0;
    $bestRate = 0.0;
    foreach($goals as $goal) {
        if(!empty($goal['active'])) $active++;
        if(empty($goal['active'])) continue;
        $conversions += (int) ($goal['conversions'] ?? 0);
        $sessions += (int) ($goal['sessions'] ?? 0);
        $bestRate = max($bestRate, (float) ($goal['conversion_rate'] ?? 0));
    }
    $cards = [
        [ __('Configured goals', __FILE__), count($goals),
            __('Goal definitions', __FILE__)],
        [ __('Active goals', __FILE__), $active,
            __('Included in reports', __FILE__)],
        [ __('Goal conversions', __FILE__), $conversions,
            __('Matching events/page hits', __FILE__)],
        [ __('Goal sessions', __FILE__), $sessions,
            __('Sessions matched by active goals', __FILE__)],
        [ __('Best rate', __FILE__), $this->num($bestRate, 2) . '%',
            __('Highest conversion rate', __FILE__)],
    ];
    $out = '<div class="pwna-cards pwna-goal-cards">';
    foreach($cards as $card) {
        $out .= '<div class="pwna-card pwna-goal-card"><div class="pwna-card-label">' . NativeAnalytics::h($card[0]) . '</div><div class="pwna-card-value">' . (is_int($card[1]) ? $this->num($card[1]) : $card[1]) . '</div><div class="pwna-card-sub">' . NativeAnalytics::h($card[2]) . '</div></div>';
    }
    $out .= '</div>';
    return $out;
}

protected function renderGoalTrendPanel(NativeAnalytics $analytics, array $goalSeries, array $goals) {
    $configured = count($goals);
    $active = 0;
    $hasConversions = false;
    foreach($goals as $goal) {
        if(!empty($goal['active'])) $active++;
    }
    foreach($goalSeries as $row) {
        if((int) ($row['views'] ?? 0) > 0 || (int) ($row['sessions'] ?? 0) > 0 || (int) ($row['uniques'] ?? 0) > 0) {
            $hasConversions = true;
            break;
        }
    }

    $out = ('<div class="pwna-panel pwna-goal-trend-panel"><h2>' . __('Goal trend', __FILE__) . '</h2>');
    if($configured < 1) {
        $out .= ('<p class="pwna-empty pwna-empty-state">' . __('No goals configured yet. Create your first event-based or page/path-based goal below, then conversions will appear here.', __FILE__) . '</p>');
        return $out . '</div>';
    }
    if($active < 1) {
        $out .= ('<p class="pwna-empty pwna-empty-state">' . __('All configured goals are inactive. Activate at least one goal to include it in conversion reports.', __FILE__) . '</p>');
        return $out . '</div>';
    }
    if(!$hasConversions) {
        $out .= ('<p class="pwna-empty pwna-empty-state">' . __('No goal conversions found in the selected date range yet. The trend chart will appear as soon as one of the active goal rules matches a tracked event or page hit.', __FILE__) . '</p>');
        return $out . '</div>';
    }

    $out .= ('<p class="pwna-note">' . __('Daily goal completions for active goals in the selected period.', __FILE__) . '</p>');
    $out .= $analytics->renderLineChart($goalSeries, 'views', __('Goal conversions by day', __FILE__), ['views' =>
        __('Conversions', __FILE__), 'uniques' =>
        __('Unique visitors', __FILE__), 'sessions' =>
        __('Sessions', __FILE__)], 'goals');
    $out .= '</div>';
    return $out;
}

protected function mapGoalRows(array $goals) {
    $rows = [];
    foreach($goals as $goal) {
        $title = (string) ($goal['title'] ?? __('Untitled goal', __FILE__));
        if(empty($goal['active'])) $title .= ' ' . __('(inactive)', __FILE__);
        $type = (string) ($goal['goal_type'] ?? 'event') === 'page'
            ? __('Page/path', __FILE__)
            : __('Event', __FILE__);
        $rate = $this->num((float) ($goal['conversion_rate'] ?? 0), 2) . ((string) ($goal['conversion_base'] ?? 'sessions') === 'uniques'
            ? __('% of unique visitors', __FILE__)
            : __('% of sessions', __FILE__));
        $rows[] = [
            NativeAnalytics::h($title),
            '<span class="pwna-break">' . $this->describeGoalRule($goal) . '</span>',
            NativeAnalytics::h($type),
            $this->num((int) ($goal['conversions'] ?? 0)),
            $this->num((int) ($goal['uniques'] ?? 0)),
            $this->num((int) ($goal['sessions'] ?? 0)),
            $rate,
        ];
    }
    if(!$rows) $rows[] = [ __('No goals configured yet.', __FILE__), '', '', '', '', '', ''];
    return $rows;
}

protected function describeGoalRule(array $goal) {
    if((string) ($goal['goal_type'] ?? 'event') === 'page') {
        $path = (string) ($goal['path_contains'] ?? '');
        return $path !== '' ? (__('Path contains', __FILE__) . ' <code>') . NativeAnalytics::h($path) . '</code>' : ('<span class="pwna-muted">' .
            __('No page/path rule yet', __FILE__) . '</span>');
    }
    $parts = [];
    if((string) ($goal['event_group'] ?? '') !== '') $parts[] = (__('Group =', __FILE__) . ' <code>') . NativeAnalytics::h((string) $goal['event_group']) . '</code>';
    if((string) ($goal['event_name'] ?? '') !== '') $parts[] = (__('Event =', __FILE__) . ' <code>') . NativeAnalytics::h((string) $goal['event_name']) . '</code>';
    if((string) ($goal['event_label_contains'] ?? '') !== '') $parts[] = (__('Label contains', __FILE__) . ' <code>') . NativeAnalytics::h((string) $goal['event_label_contains']) . '</code>';
    if((string) ($goal['event_target_contains'] ?? '') !== '') $parts[] = (__('Target contains', __FILE__) . ' <code>') . NativeAnalytics::h((string) $goal['event_target_contains']) . '</code>';
    if(!$parts) return ('<span class="pwna-muted">' . __('No event rule yet', __FILE__) . '</span>');
    return implode('<br>', $parts);
}

protected function renderFunnelPanel(NativeAnalytics $analytics, $rangeSpec, array $filters) {
    $raw = (string) $analytics->funnelSteps;
    $steps = $analytics->parseFunnelSteps($raw);
    $csrfName = $this->session->CSRF->getTokenName();
    $csrfValue = $this->session->CSRF->getTokenValue();

    $out = ('<div class="pwna-panel"><h2>' . __('Conversion funnel', __FILE__) . '</h2>');
    $out .= ('<p class="pwna-note">' . __('Define an ordered list of steps — one per line — to see how many sessions move from one step to the next within the selected date range. A session counts for a step only if it reached it after the previous step. The date range above applies; the page/template filters do not.', __FILE__) . '</p>');

    // Definition form
    $out .= '<form method="post" class="pwna-funnel-form">';
    $out .= '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">';
    $out .= '<input type="hidden" name="pwna_action" value="save_funnel">';
    $out .= ('<label class="pwna-field pwna-span-all"><span>' . __('Funnel steps', __FILE__) . '</span>');
    $out .= '<textarea name="funnel_steps" rows="6" class="pwna-funnel-input" placeholder="/&#10;Product page = /shop/*&#10;event:cta/add_to_cart&#10;Thank you = /checkout/thank-you/">' . $this->sanitizer->entities($raw) . '</textarea>';
    $out .= ('<small class="pwna-field-help">' . __('One step per line. Page steps:', __FILE__) . ' <code>/exact/path/</code>, <code>/section/*</code> ' .
        __('(prefix). Event steps:', __FILE__) . ' <code>event:group</code>, <code>event:group/name</code>, <code>event:group/name/label</code>' .
        __('. Prefix any line with', __FILE__) . ' <code>Label = </code> ' .
        __('for a custom label. Page and event steps can be mixed. Up to 8 steps.', __FILE__) . '</small></label>');
    $out .= ('<div class="pwna-funnel-actions"><button type="submit" class="ui-button">' . __('Save & run funnel', __FILE__) . '</button></div>');
    $out .= '</form>';

    if(count($steps) < 2) {
        $out .= ('<p class="pwna-empty">' . __('Add at least two steps above to build a funnel.', __FILE__) . '</p></div>');
        return $out;
    }

    $report = $this->reportData('getFunnelReport', [$steps, $rangeSpec, $filters]);
    $rows = $report['steps'] ?? [];
    $entered = (int) ($report['entered'] ?? 0);

    if($entered === 0) {
        $out .= ('<p class="pwna-empty">' . __('No sessions matched the first step in this date range. Check the paths against your Top pages, and remember paths are stored without query strings when that option is enabled.', __FILE__) . '</p></div>');
        return $out;
    }

    $out .= '<div class="pwna-funnel-chart">';
    $lastIndex = count($rows) - 1;
    foreach($rows as $i => $row) {
        $width = max(2, (float) ($row['conv_from_start'] ?? 0));
        $stepNo = $i + 1;
        $out .= '<div class="pwna-funnel-step">';
        $badge = ((string) ($row['type'] ?? 'path') === 'event')
            ? ' <span class="pwna-funnel-badge pwna-funnel-badge-event">' .
                __('event', __FILE__) . '</span>'
            : ' <span class="pwna-funnel-badge">' .
                __('page', __FILE__) . '</span>';
        $out .= '<div class="pwna-funnel-step-head"><span class="pwna-funnel-step-label"><strong>' . $stepNo . '.</strong> ' . NativeAnalytics::h((string) $row['label']) . $badge . '</span>';
        $out .= '<span class="pwna-funnel-step-meta">' . $this->num((int) $row['sessions']) . (' ' . __('sessions ·', __FILE__) . ' ') . $this->numTrim($row['conv_from_start']) . (
            __('% of start', __FILE__) . '</span></div>');
        $out .= '<div class="pwna-funnel-bar-track"><div class="pwna-funnel-bar" style="width:' . $width . '%;"></div></div>';
        if($i > 0) {
            $drop = (int) $row['dropoff'];
            $convPrev = $this->numTrim($row['conv_from_prev']);
            $out .= '<div class="pwna-funnel-transition">' . sprintf(__('%1$s%% continued from previous · %2$s dropped off', __FILE__), $convPrev, $this->num($drop)) . '</div>';
        }
        $out .= '</div>';
    }
    $out .= '</div>';

    // Summary table
    $tableRows = [];
    foreach($rows as $i => $row) {
        $tableRows[] = [
            '<strong>' . ($i + 1) . '.</strong> ' . NativeAnalytics::h((string) $row['label']),
            $this->num((int) $row['sessions']),
            $this->numTrim($row['conv_from_start']) . '%',
            $i === 0 ? '—' : $this->numTrim($row['conv_from_prev']) . '%',
            $i === 0 ? '—' : $this->num((int) $row['dropoff']),
        ];
    }
    $overall = $rows ? $rows[$lastIndex] : null;
    if($overall) {
        $out .= ('<p class="pwna-note">' . __('Overall completion:', __FILE__) . ' <strong>') . $this->numTrim($overall['conv_from_start']) . ('%</strong> ' .
            __('of the', __FILE__) . ' ')
            . $this->num($entered) . (' ' . __('sessions that entered step 1 reached the final step.', __FILE__) . '</p>');
    }
    $out .= $this->renderSimpleTable(__('Funnel steps', __FILE__), [
        __('Step', __FILE__),
        __('Sessions', __FILE__),
        __('% of start', __FILE__),
        __('% from previous', __FILE__),
        __('Drop-off', __FILE__)], $tableRows);

    $out .= '</div>';
    return $out;
}

protected function renderGoalBuilderPanel(NativeAnalytics $analytics, array $goals, array $suggestions = []) {    if(!$this->user->hasPermission('nativeanalytics-manage')) {
        return ('<div class="pwna-panel"><h2>' . __('Goal setup', __FILE__) . '</h2><p class="pwna-note">' .
            __('You need the nativeanalytics-manage permission to create or edit goals.', __FILE__) . '</p></div>');
    }
    $out = ('<div class="pwna-panel pwna-helper-panel pwna-goal-builder-panel"><h2>' . __('Goal setup', __FILE__) . '</h2>');
    $out .= ('<p class="pwna-note">' . __('Create goals from existing NativeAnalytics events or from thank-you / confirmation page paths. Use the quick setup and recent tracked values to avoid typing when possible. You can still type custom values into every field.', __FILE__) . '</p>');
    $out .= $this->renderGoalDatalists($suggestions);
    $out .= ('<h3>' . __('Create a new goal', __FILE__) . '</h3>');
    $out .= $this->renderGoalForm([], $suggestions);
    if($goals) {
        $out .= ('<h3 class="pwna-configured-goals-title">' . __('Configured goals', __FILE__) . '</h3>');
        foreach($goals as $goal) {
            $out .= '<details class="pwna-goal-detail"><summary>' . NativeAnalytics::h((string) ($goal['title'] ?? __('Untitled goal', __FILE__))) . (empty($goal['active']) ? (' <span class="pwna-muted">' .
                __('(inactive)', __FILE__) . '</span>') : '') . '</summary>';
            $out .= $this->renderGoalForm($goal, $suggestions);
            $out .= $this->renderDeleteGoalForm((int) ($goal['id'] ?? 0));
            $out .= '</details>';
        }
    }
    $out .= '</div>';
    return $out;
}

protected function renderGoalDatalists(array $suggestions) {
    $map = [
        'groups' => 'pwna-goal-groups',
        'names' => 'pwna-goal-names',
        'labels' => 'pwna-goal-labels',
        'targets' => 'pwna-goal-targets',
        'paths' => 'pwna-goal-paths',
    ];
    $out = '';
    foreach($map as $key => $id) {
        $out .= '<datalist id="' . NativeAnalytics::h($id) . '">';
        foreach((array) ($suggestions[$key] ?? []) as $value => $label) {
            $out .= '<option value="' . NativeAnalytics::h((string) $value) . '">' . NativeAnalytics::h((string) $label) . '</option>';
        }
        $out .= '</datalist>';
    }
    return $out;
}

protected function renderGoalForm(array $goal, array $suggestions = []) {
    $csrfName = $this->session->CSRF->getTokenName();
    $csrfValue = $this->session->CSRF->getTokenValue();
    $id = (int) ($goal['id'] ?? 0);
    $type = (string) ($goal['goal_type'] ?? 'event');
    if(!in_array($type, ['event', 'page'], true)) $type = 'event';
    $base = (string) ($goal['conversion_base'] ?? 'sessions');
    if(!in_array($base, ['sessions', 'uniques'], true)) $base = 'sessions';
    $active = array_key_exists('active', $goal) ? !empty($goal['active']) : true;
    $out = '<form method="post" class="pwna-goal-form" data-pwna-goal-form="1">';
    $out .= '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">';
    $out .= '<input type="hidden" name="pwna_action" value="save_goal">';
    $out .= '<input type="hidden" name="id" value="' . $id . '">';

    $out .= ('<div class="pwna-goal-section"><h3>' . __('1. Goal basics', __FILE__) . '</h3><div class="pwna-gen-grid">');
    $out .= $this->renderGoalPresetSelect();
    $out .= $this->renderGoalInput('title', __('Goal name', __FILE__), (string) ($goal['title'] ?? ''),
        __('Contact form submitted', __FILE__),
        __('A readable name used in the Goals table and conversion reports.', __FILE__));
    $out .= ('<label class="pwna-field"><span>' . __('Goal type', __FILE__) . '</span><select name="goal_type" data-pwna-goal-type><option value="event"') . ($type === 'event' ? ' selected' : '') . ('>' .
        __('Event based', __FILE__) . '</option><option value="page"') . ($type === 'page' ? ' selected' : '') . ('>' .
        __('Page/path based', __FILE__) . '</option></select><small class="pwna-field-help">' .
        __('Event goals match tracked actions. Page/path goals match visits to confirmation or thank-you pages.', __FILE__) . '</small></label>');
    $out .= ('<label class="pwna-field"><span>' . __('Conversion base', __FILE__) . '</span><select name="conversion_base"><option value="sessions"') . ($base === 'sessions' ? ' selected' : '') . ('>' .
        __('Sessions', __FILE__) . '</option><option value="uniques"') . ($base === 'uniques' ? ' selected' : '') . ('>' .
        __('Unique visitors', __FILE__) . '</option></select><small class="pwna-field-help">' .
        __('Choose what the conversion rate is measured against. Sessions is usually best for leads and forms.', __FILE__) . '</small></label>');
    $out .= ('<label class="pwna-field pwna-checkbox-field"><span>' . __('Active', __FILE__) . '</span><label><input type="checkbox" name="active" value="1"') . ($active ? ' checked' : '') . ('> ' .
        __('Include this goal in reports', __FILE__) . '</label><small class="pwna-field-help">' .
        __('Turn this off to keep the goal definition but exclude it from cards, trend charts and conversion rates.', __FILE__) . '</small></label>');
    $out .= '</div></div>';

    $out .= ('<div class="pwna-goal-section" data-pwna-goal-event-section><h3>' . __('2. Event rule', __FILE__) . '</h3>');
    $out .= ('<p class="pwna-note">' . __('Use this when the conversion is a tracked action, for example a form submit, download, phone click or custom CTA click.', __FILE__) . '</p>');
    $out .= '<div class="pwna-gen-grid">';
    $out .= $this->renderRecentEventSelect($suggestions);
    $out .= $this->renderGoalInput('event_group', __('Event group', __FILE__), (string) ($goal['event_group'] ?? ''),
        __('form, lead, download, contact', __FILE__),
        __('Exact match. Pick from recent values or type your own group.', __FILE__), 'pwna-goal-groups');
    $out .= $this->renderGoalInput('event_name', __('Event name', __FILE__), (string) ($goal['event_name'] ?? ''),
        __('form_submit, cta_contact', __FILE__),
        __('Exact match. For custom CTA buttons this is the data-pwna-event value.', __FILE__), 'pwna-goal-names');
    $out .= $this->renderGoalInput('event_label_contains', __('Event label contains', __FILE__), (string) ($goal['event_label_contains'] ?? ''),
        __('Contact, Demo, Booking', __FILE__),
        __('Optional. Use this to narrow the goal to a specific button/form label.', __FILE__), 'pwna-goal-labels');
    $out .= $this->renderGoalInput('event_target_contains', __('Event target contains', __FILE__), (string) ($goal['event_target_contains'] ?? ''),
        __('/contact/ or file name', __FILE__),
        __('Optional. Use this to narrow the goal to a specific link target, file, phone number or URL.', __FILE__), 'pwna-goal-targets');
    $out .= '</div></div>';

    $out .= ('<div class="pwna-goal-section" data-pwna-goal-page-section><h3>' . __('2. Page/path rule', __FILE__) . '</h3>');
    $out .= ('<p class="pwna-note">' . __('Use this when the conversion happens after a visitor reaches a confirmation page, for example after a form, checkout or booking flow.', __FILE__) . '</p>');
    $out .= '<div class="pwna-gen-grid">';
    $out .= $this->renderRecentPageSelect($suggestions);
    $out .= $this->renderGoalInput('path_contains', __('Page/path contains', __FILE__), (string) ($goal['path_contains'] ?? ''),
        __('/thank-you/', __FILE__),
        __('Contains match. Pick a recent path or type only the stable part of the URL, for example /thank-you/ instead of a full URL.', __FILE__), 'pwna-goal-paths');
    $out .= '</div></div>';

    $out .= '<div class="pwna-helper-actions"><button class="ui-button" type="submit">' . ($id > 0 ? __('Save goal', __FILE__) :
        __('Create goal', __FILE__)) . '</button></div>';
    $out .= '</form>';
    return $out;
}

protected function renderGoalPresetSelect() {
    $out = ('<label class="pwna-field"><span>' . __('Quick setup', __FILE__) . '</span><select data-pwna-goal-preset><option value="">' .
        __('Choose a ready-made goal...', __FILE__) . '</option>');
    $out .= ('<option value="contact_form">' . __('Contact form submitted', __FILE__) . '</option>');
    $out .= ('<option value="lead_cta">' . __('Lead / CTA button clicked', __FILE__) . '</option>');
    $out .= ('<option value="download">' . __('File downloaded', __FILE__) . '</option>');
    $out .= ('<option value="contact_click">' . __('Phone or email clicked', __FILE__) . '</option>');
    $out .= ('<option value="thank_you">' . __('Thank-you page reached', __FILE__) . '</option>');
    $out .= ('</select><small class="pwna-field-help">' . __('Optional helper. It fills the main fields with common goal patterns.', __FILE__) . '</small></label>');
    return $out;
}

protected function renderRecentEventSelect(array $suggestions) {
    $events = (array) ($suggestions['events'] ?? []);
    $out = ('<label class="pwna-field pwna-span-all"><span>' . __('Choose recent tracked event', __FILE__) . '</span><select data-pwna-goal-event-select><option value="">' .
        __('Select from recent Engagement data...', __FILE__) . '</option>');
    if($events) {
        $i = 0;
        foreach($events as $event) {
            $out .= '<option value="' . (++$i) . '" data-event-group="' . NativeAnalytics::h((string) ($event['event_group'] ?? '')) . '" data-event-name="' . NativeAnalytics::h((string) ($event['event_name'] ?? '')) . '" data-event-label="' . NativeAnalytics::h((string) ($event['event_label'] ?? '')) . '" data-event-target="' . NativeAnalytics::h((string) ($event['event_target'] ?? '')) . '">' . NativeAnalytics::h((string) ($event['title'] ?? __('Tracked event', __FILE__))) . '</option>';
        }
    } else {
        $out .= ('<option value="" disabled>' . __('No tracked events found in the selected range yet', __FILE__) . '</option>');
    }
    $out .= ('</select><small class="pwna-field-help">' . __('This fills event group, name, label and target from real tracked actions. You can edit the values after selecting.', __FILE__) . '</small></label>');
    return $out;
}

protected function renderRecentPageSelect(array $suggestions) {
    $pages = (array) ($suggestions['pages'] ?? []);
    $out = ('<label class="pwna-field pwna-span-all"><span>' . __('Choose recent page/path', __FILE__) . '</span><select data-pwna-goal-page-select><option value="">' .
        __('Select from recent traffic...', __FILE__) . '</option>');
    if($pages) {
        foreach($pages as $page) {
            $path = (string) ($page['path'] ?? '');
            $label = (string) ($page['label'] ?? $path);
            $out .= '<option value="' . NativeAnalytics::h($path) . '" data-path="' . NativeAnalytics::h($path) . '">' . NativeAnalytics::h($label) . '</option>';
        }
    } else {
        $out .= ('<option value="" disabled>' . __('No recent page paths found in the selected range yet', __FILE__) . '</option>');
    }
    $out .= ('</select><small class="pwna-field-help">' . __('Useful for confirmation pages. The path field below remains editable for custom contains matching.', __FILE__) . '</small></label>');
    return $out;
}

protected function renderGoalInput($name, $label, $value, $placeholder = '', $help = '', $listId = '') {
    $list = $listId !== '' ? ' list="' . NativeAnalytics::h($listId) . '"' : '';
    $out = '<label class="pwna-field"><span>' . NativeAnalytics::h($label) . '</span><input type="text" name="' . NativeAnalytics::h($name) . '" value="' . $this->sanitizer->entities((string) $value) . '" placeholder="' . NativeAnalytics::h((string) $placeholder) . '"' . $list . '>';
    if($help !== '') $out .= '<small class="pwna-field-help">' . NativeAnalytics::h($help) . '</small>';
    $out .= '</label>';
    return $out;
}

protected function renderDeleteGoalForm($goalId) {
    if($goalId < 1) return '';
    $csrfName = $this->session->CSRF->getTokenName();
    $csrfValue = $this->session->CSRF->getTokenValue();
    $out = '<form method="post" class="pwna-delete-goal-form" onsubmit="return confirm(this.getAttribute(\'data-pwna-confirm\'))" data-pwna-confirm="' .
        NativeAnalytics::h(__('Delete this goal? Existing analytics data is not deleted.', __FILE__)) . '">';
    $out .= '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">';
    $out .= '<input type="hidden" name="pwna_action" value="delete_goal">';
    $out .= '<input type="hidden" name="goal_id" value="' . (int) $goalId . '">';
    $out .= ('<button class="ui-button pwna-danger-button" type="submit">' . __('Delete goal', __FILE__) . '</button>');
    $out .= '</form>';
    return $out;
}

protected function renderComparePanel(NativeAnalytics $analytics, array $rangeMeta, array $compareMeta, array $summary, array $compareSummary, array $quality, array $compareQuality, array $summary404, array $compareSummary404, array $series, array $compareSeries, $pageId = 0, $template = '', array $templates = []) {
    if(!$compareMeta['enabled']) {
        return ('<div class="pwna-panel"><h2>' . __('Compare periods', __FILE__) . '</h2><p class="pwna-note">' .
            __('Use the compare filters above to choose the main date range and the comparison mode for this tab.', __FILE__) . '</p></div>');
    }

    $out = ('<div class="pwna-panel"><h2>' . __('Compare periods', __FILE__) . '</h2><p class="pwna-note">' .
        __('Selected period:', __FILE__) . ' ') . NativeAnalytics::h($rangeMeta['label']) . ('<br>' .
        __('Compared against:', __FILE__) . ' ') . NativeAnalytics::h($compareMeta['label']) . '</p>';
    $out .= ('<div class="pwna-legend"><span class="pwna-legend-item"><span class="pwna-swatch"></span>' . __('Selected period', __FILE__) . '</span><span class="pwna-legend-item"><span class="pwna-swatch compare"></span>' .
        __('Comparison period', __FILE__) . '</span></div>');
    $out .= $this->renderComparisonCards($summary, $compareSummary, $quality, $compareQuality, $summary404, $compareSummary404);
    $out .= '</div>';

    $out .= '<div class="pwna-grid-2">';
    $out .= ('<div class="pwna-panel"><h2>' . __('Views comparison', __FILE__) . '</h2><p class="pwna-note">' .
        __('The chart aligns both periods by slot so you can compare like-for-like days across the selected range.', __FILE__) . '</p>') . $analytics->renderComparisonChart($series, $compareSeries, 'views',
        __('Views comparison chart', __FILE__),
        __('Selected period', __FILE__),
        __('Comparison period', __FILE__)) . '</div>';
    $out .= ('<div class="pwna-panel"><h2>' . __('Comparison summary', __FILE__) . '</h2>') . $this->renderComparisonSummaryTable($summary, $compareSummary, $quality, $compareQuality, $summary404, $compareSummary404) . '</div>';
    $out .= '</div>';

    return $out;
}

protected function renderComparisonCards(array $summary, array $compareSummary, array $quality, array $compareQuality, array $summary404, array $compareSummary404) {
    $cards = [
        [ __('Views', __FILE__), (float) ($summary['views'] ?? 0), (float) ($compareSummary['views'] ?? 0), 0],
        [ __('Unique visitors', __FILE__), (float) ($summary['uniques'] ?? 0), (float) ($compareSummary['uniques'] ?? 0), 0],
        [ __('Sessions', __FILE__), (float) ($summary['sessions'] ?? 0), (float) ($compareSummary['sessions'] ?? 0), 0],
        [ __('Avg pages / session', __FILE__), (float) ($quality['avg_pages_per_session'] ?? 0), (float) ($compareQuality['avg_pages_per_session'] ?? 0), 2],
        [ __('Single-page rate', __FILE__), (float) ($quality['single_page_rate'] ?? 0), (float) ($compareQuality['single_page_rate'] ?? 0), 1],
        [ __('404 hits', __FILE__), (float) ($summary404['views'] ?? 0), (float) ($compareSummary404['views'] ?? 0), 0],
    ];
    $out = '<div class="pwna-compare-cards">';
    foreach($cards as $card) {
        [$label, $currentValue, $compareValue, $decimals] = $card;
        $currentText = $this->num($currentValue, $decimals);
        $compareText = $this->num($compareValue, $decimals);
        if($label === __('Single-page rate', __FILE__)) {
            $currentText .= '%';
            $compareText .= '%';
        }
        $out .= '<div class="pwna-compare-card">';
        $out .= '<div class="pwna-card-label">' . NativeAnalytics::h($label) . '</div>';
        $out .= '<div class="pwna-card-value">' . $currentText . '</div>';
        $out .= ('<div class="pwna-card-sub">' . __('Comparison:', __FILE__) . ' ') . $compareText . '</div>';
        $out .= ('<div class="pwna-compare-meta"><span>' . __('Change', __FILE__) . '</span>') . $this->renderDeltaBadge($currentValue, $compareValue, $decimals) . '</div>';
        $out .= '</div>';
    }
    $out .= '</div>';
    return $out;
}

protected function renderComparisonSummaryTable(array $summary, array $compareSummary, array $quality, array $compareQuality, array $summary404, array $compareSummary404) {
    $rows = [
        [ __('Views', __FILE__), $this->num((int) ($summary['views'] ?? 0)), $this->num((int) ($compareSummary['views'] ?? 0)), $this->renderDeltaBadge((float) ($summary['views'] ?? 0), (float) ($compareSummary['views'] ?? 0))],
        [ __('Unique visitors', __FILE__), $this->num((int) ($summary['uniques'] ?? 0)), $this->num((int) ($compareSummary['uniques'] ?? 0)), $this->renderDeltaBadge((float) ($summary['uniques'] ?? 0), (float) ($compareSummary['uniques'] ?? 0))],
        [ __('Sessions', __FILE__), $this->num((int) ($summary['sessions'] ?? 0)), $this->num((int) ($compareSummary['sessions'] ?? 0)), $this->renderDeltaBadge((float) ($summary['sessions'] ?? 0), (float) ($compareSummary['sessions'] ?? 0))],
        [ __('Avg pages / session', __FILE__), $this->num((float) ($quality['avg_pages_per_session'] ?? 0), 2), $this->num((float) ($compareQuality['avg_pages_per_session'] ?? 0), 2), $this->renderDeltaBadge((float) ($quality['avg_pages_per_session'] ?? 0), (float) ($compareQuality['avg_pages_per_session'] ?? 0), 1)],
        [ __('Single-page rate', __FILE__), $this->num((float) ($quality['single_page_rate'] ?? 0), 1) . '%', $this->num((float) ($compareQuality['single_page_rate'] ?? 0), 1) . '%', $this->renderDeltaBadge((float) ($quality['single_page_rate'] ?? 0), (float) ($compareQuality['single_page_rate'] ?? 0), 1)],
        [ __('404 hits', __FILE__), $this->num((int) ($summary404['views'] ?? 0)), $this->num((int) ($compareSummary404['views'] ?? 0)), $this->renderDeltaBadge((float) ($summary404['views'] ?? 0), (float) ($compareSummary404['views'] ?? 0))],
    ];
    return $this->renderSimpleTableBodyOnly([ __('Metric', __FILE__),
        __('Selected period', __FILE__),
        __('Comparison', __FILE__),
        __('Change', __FILE__)], $rows);
}

protected function renderDeltaBadge($current, $compare, $decimals = 0) {
    $delta = $this->calculateDelta($current, $compare);
    $class = 'pwna-delta is-flat';
    if($delta > 0.001) $class = 'pwna-delta is-up';
    elseif($delta < -0.001) $class = 'pwna-delta is-down';
    return '<span class="' . $class . '"><span>' . $this->formatDeltaText($current, $compare, $decimals, true) . '</span></span>';
}

protected function calculateDelta($current, $compare) {
    $current = (float) $current;
    $compare = (float) $compare;
    if(abs($compare) < 0.00001) {
        if(abs($current) < 0.00001) return 0.0;
        return 100.0;
    }
    return (($current - $compare) / $compare) * 100;
}

protected function formatDeltaText($current, $compare, $decimals = 0, $html = false) {
    $delta = $this->calculateDelta($current, $compare);
    if(abs((float) $compare) < 0.00001 && abs((float) $current) < 0.00001) return '0%';
    if(abs((float) $compare) < 0.00001) return $html
        ? __('new', __FILE__)
        : NativeAnalytics::plain(__('new', __FILE__));
    $prefix = $delta > 0 ? '+' : '';
    $decimals = max(0, (int) $decimals);
    return $prefix . ($html ? $this->num($delta, $decimals) : number_format($delta, $decimals)) . '%';
}

protected function renderHelpIcon($text, $label = 'Help', $extraClass = '') {
    $text = trim((string) $text);
    if($text === '') return '';
    $class = trim('pwna-help-tip ' . (string) $extraClass);
    return '<span class="' . NativeAnalytics::h($class) . '" tabindex="0" aria-label="' . NativeAnalytics::h($label) . '"><span class="pwna-help-tip-icon">?</span><span class="pwna-help-tip-bubble">' . nl2br(NativeAnalytics::h($text)) . '</span></span>';
}

    protected function renderManageActions() {
        if(!$this->user->hasPermission('nativeanalytics-manage')) return '';
        $csrfName = $this->session->CSRF->getTokenName();
        $csrfValue = $this->session->CSRF->getTokenValue();
        $actions = [
            'rebuild_today' => [
                'label' => __('Rebuild today', __FILE__),
                'help' => __("Recalculates today's daily summary from raw tracked hits. Useful after testing or when you want to refresh today's totals immediately.", __FILE__),
            ],
            'rebuild_yesterday' => [
                'label' => __('Rebuild yesterday', __FILE__),
                'help' => __("Recalculates yesterday's daily summary from raw tracked hits.", __FILE__),
            ],
            'purge_hits' => [
                'label' => __('Purge old raw hits', __FILE__),
                'help' => __('Deletes older raw page-hit records according to the module retention rules. Aggregated summary data stays available.', __FILE__),
            ],
            'purge_events' => [
                'label' => __('Purge old raw events', __FILE__),
                'help' => __('Deletes older raw engagement events according to the module retention rules. Event and goal aggregates stay available.', __FILE__),
            ],
            'purge_realtime' => [
                'label' => __('Purge old realtime sessions', __FILE__),
                'help' => __('Removes stale current-visitor rows that are older than the realtime visitor window.', __FILE__),
            ],
            'cleanup_404s' => [
                'label' => __('Cleanup resolvable 404s', __FILE__),
                'help' => __('Removes 404 hits whose paths now resolve to a valid page via PagePathHistory, ProcessRedirects or Jumplinks. Useful after renaming pages or adding redirects.', __FILE__),
            ],
            'cleanup_suspicious' => [
                'label' => __('Cleanup suspicious probes', __FILE__),
                'help' => __('Removes tracked hits whose paths match the suspicious-path patterns from the module config (e.g. /wp-admin, /.env, /xmlrpc.php). Useful for cleaning out probe attempts logged before the filter was configured.', __FILE__),
            ],
        ];
        $out = ('<div class="pwna-panel"><h2>' . __('Maintenance', __FILE__) . '</h2><div class="pwna-actions">');
        foreach($actions as $value => $item) {
            $out .= '<div class="pwna-action-item">';
            $out .= '<div class="pwna-action-button-wrap">';
            $out .= '<form method="post">';
            $out .= '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">';
            $out .= '<input type="hidden" name="pwna_action" value="' . NativeAnalytics::h($value) . '">';
            $out .= '<button class="ui-button pwna-button-tip" type="submit" data-pwna-tip="' . NativeAnalytics::h($item['help']) . '">' . NativeAnalytics::h($item['label']) . '</button></form>';
            $out .= '</div>';
            $out .= '</div>';
        }
        $out .= '</div>';
        $out .= '<div class="pwna-danger-zone">';
        $out .= ('<h3>' . __('Danger zone', __FILE__) . '</h3>');
        $out .= ('<p class="pwna-note">' . __('Reset analytics data permanently deletes all tracked page views, sessions, daily aggregates, goal aggregates and engagement events. Goal definitions stay intact. Module settings and dashboard pages stay intact.', __FILE__) . '</p>');
        $out .= '<form method="post" onsubmit="return confirm(this.getAttribute(\'data-pwna-confirm\'))" data-pwna-confirm="' .
            NativeAnalytics::h(__('Are you sure you want to reset all analytics data? This cannot be undone.', __FILE__)) . '">';
        $out .= '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">';
        $out .= '<input type="hidden" name="pwna_action" value="reset_analytics_data">';
        $out .= ('<button class="ui-button pwna-danger-button" type="submit">' . __('Reset analytics data', __FILE__) . '</button>');
        $out .= '</form>';
        $out .= '</div></div>';
        return $out;
    }

    protected function renderCards(array $summary, array $current, array $summary404, array $quality) {
        $avgTime = (int) ($quality['avg_time_on_page'] ?? 0);
        $avgTimeLabel = $avgTime > 0 ? ($avgTime >= 60 ? floor($avgTime / 60) . 'm ' . ($avgTime % 60) . 's' : $avgTime . 's') : '—';
        $cards = [
            [ __('Views', __FILE__), number_format((int) ($summary['views'] ?? 0)), 'views', (int) ($summary['views'] ?? 0)],
            [ __('Unique visitors', __FILE__), number_format((int) ($summary['uniques'] ?? 0)), 'uniques', (int) ($summary['uniques'] ?? 0)],
            [ __('Sessions', __FILE__), number_format((int) ($summary['sessions'] ?? 0)), 'sessions', (int) ($summary['sessions'] ?? 0)],
            [ __('Avg pages / session', __FILE__), number_format((float) ($quality['avg_pages_per_session'] ?? 0), 2), 'avg_pages_per_session', round((float) ($quality['avg_pages_per_session'] ?? 0), 2) . '|2'],
            [ __('Single-page rate', __FILE__), number_format((float) ($quality['single_page_rate'] ?? 0), 1) . '%', 'single_page_rate', round((float) ($quality['single_page_rate'] ?? 0), 1) . '|1|%'],
            [ __('Avg active time / session', __FILE__), $avgTimeLabel, 'avg_time_on_page'],
            [ __('Current visitors', __FILE__), number_format((int) ($current['current_uniques'] ?? $current['current_visitors'] ?? 0)), 'current_visitors'],
            [ __('404 hits', __FILE__), number_format((int) ($summary404['views'] ?? 0)), 'hits_404', (int) ($summary404['views'] ?? 0)],
        ];
        $out = '<div class="pwna-cards">';
        foreach($cards as $card) {
            $out .= '<div class="pwna-card"><div class="pwna-card-label">' . NativeAnalytics::h($card[0]) . '</div><div class="pwna-card-value" data-pwna-card="' . NativeAnalytics::h($card[2]) . '"' . (isset($card[3]) ? ' data-pwna-number="' . NativeAnalytics::h((string) $card[3]) . '"' : '') . '>' . $card[1] . '</div></div>';
        }
        $out .= '</div>';
        return $out;
    }

    protected function renderCurrentVisitorsPanel(NativeAnalytics $analytics, array $rows, $minutes) {
        $out = ('<div class="pwna-panel" id="pwna-current-panel"><h2>' . __('Current visitors', __FILE__) . ' <span id="pwna-live-status" class="pwna-live-status" data-state=""></span></h2>');
        $out .= '<p class="pwna-note" id="pwna-current-note">' . sprintf(__('Active in the last %d minutes.', __FILE__), (int) $minutes) . '</p>';
        if(!$rows) {
            $out .= ('<div id="pwna-current-body"><p class="pwna-empty">' . __('No active visitors right now.', __FILE__) . '</p></div></div>');
            return $out;
        }
        $canBlock = $this->user->hasPermission('nativeanalytics-manage');
        $csrfName = $this->session->CSRF->getTokenName();
        $csrfValue = $this->session->CSRF->getTokenValue();

        // The sessions table does not store ip_hash (only visitor_hash). To still
        // offer the "Block" action we resolve each visitor_hash to its most recent
        // ip_hash from the hits table in a single bulk query.
        $visitorIpMap = [];
        if($canBlock) {
            $visitorHashes = [];
            foreach($rows as $row) {
                if(!empty($row['visitor_hash'])) $visitorHashes[(string) $row['visitor_hash']] = true;
            }
            $visitorHashes = array_keys($visitorHashes);
            if($visitorHashes) {
                try {
                    $db = $this->wire('database');
                    $placeholders = implode(',', array_fill(0, count($visitorHashes), '?'));
                    $stmt = $db->prepare("SELECT visitor_hash, ip_hash
                                          FROM `" . NativeAnalytics::HITS_TABLE . "`
                                          WHERE visitor_hash IN ({$placeholders})
                                            AND ip_hash <> ''
                                          ORDER BY created_at DESC");
                    $stmt->execute($visitorHashes);
                    while($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                        $vh = (string) $r['visitor_hash'];
                        if(!isset($visitorIpMap[$vh])) $visitorIpMap[$vh] = (string) $r['ip_hash'];
                    }
                } catch(\Throwable $e) {
                    // ignore - Block buttons just won't render
                }
            }
        }

        $mapped = [];
        foreach($rows as $row) {
            $pageLabel = $this->pathLink($row['current_path']);
            if(!empty($row['page_title'])) {
                $pageLabel = '<strong>' . NativeAnalytics::h(strip_tags((string) $row['page_title'])) . '</strong><br><span class="pwna-muted">' . $this->pathLink($row['current_path']) . '</span>';
            }
            if((int) ($row['status_code'] ?? 200) === 404) {
                $pageLabel .= '<br><span class="pwna-badge">404</span>';
            }
            // Block IP button (only for users with manage permission, only if we have an ip_hash)
            $actionCell = '';
            $rowIpHash = '';
            if(!empty($row['visitor_hash']) && isset($visitorIpMap[(string) $row['visitor_hash']])) {
                $rowIpHash = $visitorIpMap[(string) $row['visitor_hash']];
            }
            if($canBlock && $rowIpHash !== '') {
                $hashShort = substr($rowIpHash, 0, 12);
                $actionCell = '<form method="post" style="display:inline" onsubmit="return confirm(this.getAttribute(\'data-pwna-confirm\'))" data-pwna-confirm="' .
                    NativeAnalytics::h(__('Block this IP from future tracking? This will silently drop all requests from this visitor.', __FILE__)) . '">'
                    . '<input type="hidden" name="' . NativeAnalytics::h($csrfName) . '" value="' . NativeAnalytics::h($csrfValue) . '">'
                    . '<input type="hidden" name="pwna_action" value="block_ip">'
                    . '<input type="hidden" name="ip_hash" value="' . NativeAnalytics::h($rowIpHash) . '">'
                    . '<button type="submit" class="pwna-secondary-btn" title="' . __('Block this visitor IP', __FILE__) . ' (hash: ' . NativeAnalytics::h($hashShort) . '…)" style="padding:2px 8px;font-size:11px;">' .
                        __('Block', __FILE__) . '</button>'
                    . '</form>';
            }
            $rowCells = [
                $pageLabel,
                NativeAnalytics::h((string) $row['device_type']),
                NativeAnalytics::h((string) $row['browser']),
                NativeAnalytics::h($this->formatDateTime($analytics, $row['last_seen_at'])),
            ];
            if($canBlock) $rowCells[] = $actionCell;
            $mapped[] = $rowCells;
        }
        $headers = [ __('Page', __FILE__),
            __('Device', __FILE__),
            __('Browser', __FILE__),
            __('Last seen', __FILE__)];
        if($canBlock) $headers[] = __('Action', __FILE__);
        $out .= '<div id="pwna-current-body">' . $this->renderSimpleTableBodyOnly($headers, $mapped) . '</div>';
        $out .= '</div>';
        return $out;
    }

    protected function renderSimpleTable($title, array $headers, array $rows, $searchable = false) {
        $out = '<div class="pwna-panel"><h2>' . NativeAnalytics::h($title) . '</h2>';
        if(!$rows) return $out . ('<p class="pwna-empty">' . __('No data yet.', __FILE__) . '</p></div>');
        if($searchable && count($rows) > 10) {
            $uid = 'pwna-search-' . substr(md5($title), 0, 8);
            $out .= '<div class="pwna-table-search-wrap"><input type="search" class="pwna-table-search" data-pwna-table="' . $uid . '" data-pwna-empty="' .
                NativeAnalytics::h(__('No results match your search.', __FILE__)) . '" placeholder="' .
                NativeAnalytics::h(__('Filter this table…', __FILE__)) . '" aria-label="' .
                NativeAnalytics::h(__('Filter this table…', __FILE__)) . '"></div>';
            return $out . $this->renderSimpleTableBodyOnly($headers, $rows, $uid) . '</div>';
        }
        return $out . $this->renderSimpleTableBodyOnly($headers, $rows) . '</div>';
    }

    protected function renderSimpleTableBodyOnly(array $headers, array $rows, $tableId = '') {
        $idAttr = $tableId ? ' id="' . NativeAnalytics::h($tableId) . '"' : '';
        $out = '<div class="pwna-table-wrap"><table class="pwna-table"' . $idAttr . '><thead><tr>';
        foreach($headers as $header) $out .= '<th>' . NativeAnalytics::h($header) . '</th>';
        $out .= '</tr></thead><tbody>';
        foreach($rows as $row) {
            $out .= '<tr>';
            foreach($row as $cell) $out .= '<td>' . $cell . '</td>';
            $out .= '</tr>';
        }
        $out .= '</tbody></table></div>';
        return $out;
    }

protected function renderTableSearchScript() {
    $nonce = $this->getScriptNonceAttribute();
    return '<script' . $nonce . '>(function(){
function initSearch(input) {
  if(input.dataset.pwnaSearchInit === "1") return;
  input.dataset.pwnaSearchInit = "1";
  var tableId = input.getAttribute("data-pwna-table");
  var table = tableId ? document.getElementById(tableId) : null;
  if(!table) return;
  input.addEventListener("input", function() {
    var q = input.value.toLowerCase().trim();
    var rows = table.querySelectorAll("tbody tr");
    var shown = 0;
    rows.forEach(function(row) {
      var text = row.textContent.toLowerCase();
      var match = !q || text.indexOf(q) !== -1;
      row.style.display = match ? "" : "none";
      if(match) shown++;
    });
    // Show "no results" row if all hidden
    var noResults = table.querySelector("tr.pwna-no-results");
    if(!noResults) {
      noResults = document.createElement("tr");
      noResults.className = "pwna-no-results";
      var td = document.createElement("td");
      td.colSpan = table.querySelectorAll("thead th").length || 99;
      td.style.cssText = "text-align:center;padding:12px;color:#888;font-style:italic";
      td.textContent = input.getAttribute("data-pwna-empty") || "";
      noResults.appendChild(td);
      table.querySelector("tbody").appendChild(noResults);
    }
    noResults.style.display = (q && shown === 0) ? "" : "none";
  });
}
function init() {
  document.querySelectorAll(".pwna-table-search").forEach(initSearch);
}
(window.PWNA_inits = window.PWNA_inits || []).push(init);
if(document.readyState === "loading") { document.addEventListener("DOMContentLoaded", init); } else { init(); }
})();</script>';
}

protected function renderExportDropdownScript() {
    $nonce = $this->getScriptNonceAttribute();
    return '<script' . $nonce . '>(function(){
function init() {
  if(!initDocument.done) { initDocument.done = true; initDocument(); }
  document.querySelectorAll(".pwna-export-dropdown").forEach(function(dd) {
    if(dd.dataset.pwnaDropInit === "1") return;
    dd.dataset.pwnaDropInit = "1";
    var btn = dd.querySelector(".pwna-export-dropdown-btn");
    if(!btn) return;
    btn.addEventListener("click", function(e) {
      e.stopPropagation();
      var open = dd.classList.toggle("is-open");
      btn.setAttribute("aria-expanded", open ? "true" : "false");
    });
  });
}
function initDocument() {
  document.addEventListener("click", function() {
    document.querySelectorAll(".pwna-export-dropdown.is-open").forEach(function(dd) {
      dd.classList.remove("is-open");
      var btn = dd.querySelector(".pwna-export-dropdown-btn");
      if(btn) btn.setAttribute("aria-expanded", "false");
    });
  });
  document.addEventListener("keydown", function(e) {
    if(e.key === "Escape") {
      document.querySelectorAll(".pwna-export-dropdown.is-open").forEach(function(dd) {
        dd.classList.remove("is-open");
        var btn = dd.querySelector(".pwna-export-dropdown-btn");
        if(btn) { btn.setAttribute("aria-expanded", "false"); btn.focus(); }
      });
    }
  });
}
(window.PWNA_inits = window.PWNA_inits || []).push(init);
if(document.readyState === "loading") { document.addEventListener("DOMContentLoaded", init); } else { init(); }
})();</script>';
}

protected function renderChartTooltipScript() {
    $nonce = $this->getScriptNonceAttribute();
    return '<script' . $nonce . '>(function(){function init(){document.querySelectorAll(".pwna-chart-wrap").forEach(function(wrap){if(wrap.dataset.pwnaTooltipInit==="1")return;wrap.dataset.pwnaTooltipInit="1";var tip=wrap.querySelector(".pwna-chart-tooltip");if(!tip)return;var dayEl=tip.querySelector(".pwna-chart-tooltip-day:not([data-pwna-tip])");var timeEl=tip.querySelector(".pwna-chart-tooltip-time");var viewsEl=tip.querySelector("[data-pwna-tip=views]");var uniquesEl=tip.querySelector("[data-pwna-tip=uniques]");var sessionsEl=tip.querySelector("[data-pwna-tip=sessions]");var compareWrap=tip.querySelector(".pwna-chart-tooltip-compare");var compareDay=tip.querySelector("[data-pwna-tip=compare-day]");var compareViews=tip.querySelector("[data-pwna-tip=compare-views]");var compareUniques=tip.querySelector("[data-pwna-tip=compare-uniques]");var compareSessions=tip.querySelector("[data-pwna-tip=compare-sessions]");function place(ev){if(!ev)return;var rect=wrap.getBoundingClientRect();var x=(ev.clientX-rect.left)+14;var y=(ev.clientY-rect.top)-12;var maxX=Math.max(8,rect.width-tip.offsetWidth-8);var maxY=Math.max(8,rect.height-tip.offsetHeight-8);tip.style.left=Math.max(8,Math.min(x,maxX))+"px";tip.style.top=Math.max(8,Math.min(y,maxY))+"px";}function activate(point,ev){wrap.querySelectorAll(".pwna-point.is-active").forEach(function(el){el.classList.remove("is-active");});point.classList.add("is-active");if(dayEl)dayEl.textContent=point.getAttribute("data-label")||"";var timeText=point.getAttribute("data-time")||"";if(timeEl){timeEl.textContent=timeText;timeEl.hidden=!timeText;}if(viewsEl)viewsEl.textContent=point.getAttribute("data-views")||"0";if(uniquesEl)uniquesEl.textContent=point.getAttribute("data-uniques")||"0";if(sessionsEl)sessionsEl.textContent=point.getAttribute("data-sessions")||"0";var hasCompare=point.hasAttribute("data-compare-label");if(compareWrap){compareWrap.hidden=!hasCompare;if(hasCompare){if(compareDay)compareDay.textContent=point.getAttribute("data-compare-label")||"";if(compareViews)compareViews.textContent=point.getAttribute("data-compare-views")||"0";if(compareUniques)compareUniques.textContent=point.getAttribute("data-compare-uniques")||"0";if(compareSessions)compareSessions.textContent=point.getAttribute("data-compare-sessions")||"0";}}tip.hidden=false;place(ev);}wrap.querySelectorAll(".pwna-point").forEach(function(point){if(point.dataset.pwnaTooltipPoint==="1")return;point.dataset.pwnaTooltipPoint="1";point.addEventListener("mouseenter",function(ev){activate(point,ev);});point.addEventListener("mousemove",function(ev){place(ev);});});wrap.addEventListener("mouseleave",function(){wrap.querySelectorAll(".pwna-point.is-active").forEach(function(el){el.classList.remove("is-active");});tip.hidden=true;});});}window.PWNA_initChartTooltips=init;(window.PWNA_inits=window.PWNA_inits||[]).push(init);if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",init);}else{init();}})();</script>';
}
        protected function renderAutoRefreshScript(array $rangeMeta, $minutes, $pageId, $template) {
        /** @var NativeAnalytics $analytics */
        $analytics = $this->modules->get('NativeAnalytics');
        $endpoint = $analytics->getRealtimeEndpointUrl();
        $payload = [
            'endpoint' => $endpoint,
            'rangeDays' => max(1, (int) $rangeMeta['rangeDays']),
            'fromDate' => (string) $rangeMeta['fromDate'],
            'toDate' => (string) $rangeMeta['toDate'],
            'minutes' => (int) $minutes,
            'pageId' => (int) $pageId,
            'template' => (string) $template,
            'canBlock' => $this->user->hasPermission('nativeanalytics-manage'),
            'root' => rtrim((string) $this->wire('config')->urls->root, '/'),
            'csrfName' => $this->session->CSRF->getTokenName(),
            'csrfValue' => $this->session->CSRF->getTokenValue(),
            'chartGeometry' => $analytics->getChartGeometry(),
            'liveCharts' => ((string) $rangeMeta['fromDate'] === '' && (string) $rangeMeta['toDate'] === ''),
            // Texts used by the live-update script, so they can be translated.
            't' => array_map(['\\ProcessWire\\NativeAnalytics', 'plain'], [
                'active' => sprintf(__('Active in the last %d minutes.', __FILE__), (int) $minutes),
                'none' => __('No active visitors right now.', __FILE__),
                'page' => __('Page', __FILE__),
                'device' => __('Device', __FILE__),
                'browser' => __('Browser', __FILE__),
                'lastSeen' => __('Last seen', __FILE__),
                'block' => __('Block', __FILE__),
                'action' => __('Action', __FILE__),
                'confirmBlock' => __('Block this IP from future tracking? This will silently drop all requests from this visitor.', __FILE__),
                'blockTitle' => __('Block this visitor IP', __FILE__),
                'failed' => __('Update failed', __FILE__),
                'live' => __('Live · updated just now', __FILE__),
                'updated' => __('Updated just now', __FILE__),
                'paused' => __('Paused (tab hidden)', __FILE__),
            ]),
            'refreshMs' => (function() use ($analytics) {
                $secs = (int) $analytics->realtimeRefreshSeconds;
                if($secs <= 0) return 0;
                return max(5, min(300, $secs)) * 1000;
            })(),
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if($json === false) $json = '{}';
        $nonceAttr = $this->getScriptNonceAttribute();
        $script = <<<'HTML'
<script__PWNA_NONCE__>
(function(){
  var cfg = __PWNA_JSON__;
  var T = cfg.t || {};
  if(!cfg || !cfg.endpoint || !window.fetch) return;
  function fmt(n, d, suf) {
    var num = Number(n || 0);
    try {
      // Some languages (Slovenian, Spanish) leave four-digit numbers ungrouped: 7696 next to 10.794. Group all.
      var out = new Intl.NumberFormat(undefined, { minimumFractionDigits: d || 0, maximumFractionDigits: d || 0, useGrouping: 'always' }).format(num);
      return out + (suf || '');
    } catch(e) { return String(num) + (suf || ''); }
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c] || c; }); }
  function attrEsc(s) { return String(s == null ? '' : s).replace(/\\/g,'\\\\').replace(/"/g,'\\"'); }
  function setText(sel, val) { var el = document.querySelector(sel); if(el) el.textContent = val; }
  function updateCards(data) {
    if(!data) return;
    setText('[data-pwna-card=current_visitors]', fmt(data.current && (data.current.current_uniques || data.current.current_visitors)));
    if(!data.summary) return; // totals come only when they are due
    setText('[data-pwna-card=views]', fmt(data.summary && data.summary.views));
    setText('[data-pwna-card=uniques]', fmt(data.summary && data.summary.uniques));
    setText('[data-pwna-card=sessions]', fmt(data.summary && data.summary.sessions));
    setText('[data-pwna-card=avg_pages_per_session]', fmt(data.sessionQuality && data.sessionQuality.avg_pages_per_session, 2));
    setText('[data-pwna-card=single_page_rate]', fmt(data.sessionQuality && data.sessionQuality.single_page_rate, 1, '%'));
    (function(){ var secs = data.sessionQuality && data.sessionQuality.avg_time_on_page ? parseInt(data.sessionQuality.avg_time_on_page, 10) : 0; var label = secs > 0 ? (secs >= 60 ? Math.floor(secs/60) + 'm ' + (secs%60) + 's' : secs + 's') : '—'; setText('[data-pwna-card=avg_time_on_page]', label); }());
    setText('[data-pwna-card=hits_404]', fmt(data.summary404 && data.summary404.views));
    setText('#pwna-health-hits', fmt(data.health && data.health.hits_count));
    setText('#pwna-health-sessions', fmt(data.health && data.health.sessions_count));
    setText('#pwna-health-daily', fmt(data.health && data.health.daily_count));
    setText('#pwna-health-events', fmt(data.health && data.health.events_count));
    setText('#pwna-health-last-hit', (data.health && data.health.last_hit_at) || '—');
    setText('#pwna-health-last-session', (data.health && data.health.last_session_at) || '—');
    setText('#pwna-health-last-event', (data.health && data.health.last_event_at) || '—');
  }
  function blockForm(hash) {
    if(!cfg.canBlock || !hash) return '';
    var shortHash = String(hash).substring(0, 12);
    return '<form method="post" style="display:inline" onsubmit="return confirm(this.getAttribute(\'data-pwna-confirm\'))" data-pwna-confirm="' + esc(T.confirmBlock) + '">'
      + '<input type="hidden" name="' + esc(cfg.csrfName || '') + '" value="' + esc(cfg.csrfValue || '') + '">'
      + '<input type="hidden" name="pwna_action" value="block_ip">'
      + '<input type="hidden" name="ip_hash" value="' + esc(hash) + '">'
      + '<button type="submit" class="pwna-secondary-btn" title="' + esc(T.blockTitle) + ' (hash: ' + esc(shortHash) + '…)" style="padding:2px 8px;font-size:11px;">' + esc(T.block) + '</button>'
      + '</form>';
  }
  function renderCurrent(rows) {
    var note = document.getElementById('pwna-current-note');
    if(note) note.textContent = T.active;
    var wrap = document.getElementById('pwna-current-body');
    if(!wrap) return;
    if(!rows || !rows.length) { wrap.innerHTML = '<p class="pwna-empty">' + esc(T.none) + '</p>'; return; }
    var heads = cfg.canBlock ? '<th>' + esc(T.action) + '</th>' : '';
    var html = '<div class="pwna-table-wrap"><table class="pwna-table"><thead><tr><th>' + esc(T.page) + '</th><th>' + esc(T.device) + '</th><th>' + esc(T.browser) + '</th><th>' + esc(T.lastSeen) + '</th>' + heads + '</tr></thead><tbody>';
    rows.forEach(function(row){
      var path = String(row.current_path || '/');
      // Only plain paths of this site become links.
      var page = /^\/(?![\/\\])[^\x00-\x1f]*$/.test(path) ? '<a class="pwna-path-link" href="' + esc((cfg.root || '') + path) + '">' + esc(path) + '</a>' : esc(path);
      var title = String(row.page_title || '').replace(/<[^>]*>/g, '').trim();
      if(title) page = '<strong>' + esc(title) + '</strong><br><span class="pwna-muted">' + page + '</span>';
      if(Number(row.status_code || 200) === 404) page += '<br><span class="pwna-badge">404</span>';
      html += '<tr><td>' + page + '</td><td>' + esc(row.device_type || '') + '</td><td>' + esc(row.browser || '') + '</td><td>' + esc(row.last_seen_at || '') + '</td>';
      if(cfg.canBlock) html += '<td>' + blockForm(row.ip_hash || '') + '</td>';
      html += '</tr>';
    });
    html += '</tbody></table></div>';
    wrap.innerHTML = html;
  }
  function updateCharts(slots) {
    if(!slots || !cfg.liveCharts || !cfg.chartGeometry) return;
    Object.keys(slots).forEach(function(id){
      var wrap = document.querySelector('[data-pwna-chart-live="' + attrEsc(id) + '"]');
      var slot = slots[id];
      if(!wrap || !slot) return;
      var key = String(slot.key == null ? '' : slot.key);
      var point = wrap.querySelector('.pwna-point[data-key="' + attrEsc(key) + '"]');
      if(!point) { refetchCharts(); return; }
      var g = cfg.chartGeometry;
      var metric = Number(slot.views || 0);
      var max = 1;
      wrap.querySelectorAll('.pwna-point').forEach(function(p){ max = Math.max(max, Number(p.getAttribute('data-views') || 0), metric); });
      var points = [];
      var all = Array.prototype.slice.call(wrap.querySelectorAll('.pwna-point'));
      all.forEach(function(p){
        if(p === point) {
          p.setAttribute('data-label', slot.label || p.getAttribute('data-label') || '');
          if(slot.time) p.setAttribute('data-time', slot.time);
          p.setAttribute('data-views', String(slot.views || 0));
          p.setAttribute('data-uniques', String(slot.uniques || 0));
          p.setAttribute('data-sessions', String(slot.sessions || 0));
        }
        var val = Number(p.getAttribute('data-views') || 0);
        var y = Number(g.padY) + Number(g.plotHeight) - ((val / max) * Number(g.plotHeight));
        p.setAttribute('cy', String(Math.round(y * 100) / 100));
        points.push((p.getAttribute('cx') || '0') + ',' + p.getAttribute('cy'));
      });
      var line = wrap.querySelector('.pwna-line');
      if(line) line.setAttribute('points', points.join(' '));
      for(var i=0;i<=4;i++){
        var v = Math.round((max / 4) * i);
        var y2 = Number(g.padY) + Number(g.plotHeight) - ((v / max) * Number(g.plotHeight));
        var grid = wrap.querySelector('[data-pwna-grid="' + i + '"]');
        var label = wrap.querySelector('[data-pwna-grid-label="' + i + '"]');
        if(grid){ grid.setAttribute('y1', String(Math.round(y2 * 100) / 100)); grid.setAttribute('y2', String(Math.round(y2 * 100) / 100)); }
        // few views: several steps round to the same number, write it once
        if(label){ label.setAttribute('y', String(Math.round((y2 + 4) * 100) / 100)); label.textContent = (i > 0 && v === Math.round((max / 4) * (i - 1))) ? '' : fmt(v, 0); }
      }
    });
  }
  var refetchingCharts = false;
  function refetchCharts() {
    if(refetchingCharts || !cfg.liveCharts) return;
    var live = Array.prototype.slice.call(document.querySelectorAll('[data-pwna-chart-live]')).map(function(el){ return el.getAttribute('data-pwna-chart-live'); }).filter(Boolean);
    if(!live.length) return;
    refetchingCharts = true;
    var url = buildUrl();
    url.searchParams.set('render_charts', live.join(','));
    fetch(url.toString(), { credentials: 'same-origin' })
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(data){
        if(!data || data.ok === false || !data.chartHtml) return;
        Object.keys(data.chartHtml).forEach(function(id){
          var wrap = document.querySelector('[data-pwna-chart-live="' + attrEsc(id) + '"]');
          if(!wrap) return;
          var holder = document.createElement('div');
          holder.innerHTML = data.chartHtml[id];
          var next = holder.firstElementChild;
          if(next) wrap.replaceWith(next);
        });
        if(window.PWNA_initChartTooltips) window.PWNA_initChartTooltips();
      })
      .catch(function(){})
      .then(function(){ refetchingCharts = false; });
  }
  function buildUrl() {
    var url = new URL(cfg.endpoint, window.location.origin);
    url.searchParams.set('range_days', String(cfg.rangeDays));
    url.searchParams.set('minutes', String(cfg.minutes));
    if(cfg.fromDate) url.searchParams.set('from_date', cfg.fromDate);
    if(cfg.toDate) url.searchParams.set('to_date', cfg.toDate);
    if(cfg.pageId > 0) url.searchParams.set('page_id', String(cfg.pageId));
    if(cfg.template) url.searchParams.set('template', cfg.template);
    return url;
  }
  function setLiveStatus(text, state) {
    var el = document.getElementById('pwna-live-status');
    if(!el) return;
    el.textContent = text;
    el.setAttribute('data-state', state || '');
  }
  // The server writes numbers in one fixed format; show them the way this
  // browser does from the start, not only after the first live update.
  function initCards() {
    document.querySelectorAll('[data-pwna-number]').forEach(function(el){
      var p = el.getAttribute('data-pwna-number').split('|');
      el.removeAttribute('data-pwna-number');
      el.textContent = fmt(p[0], Number(p[1] || 0), p[2] || '');
    });
  }
  (window.PWNA_inits = window.PWNA_inits || []).push(initCards);
  initCards();

  // The page was just rendered with the totals, so the first request does not repeat them.
  var totalsAt = Date.now();
  function totalsDue() {
    if(Date.now() - totalsAt < 60000) return false;
    return !!document.querySelector('[data-pwna-card=views], [data-pwna-chart-live], #pwna-health-hits');
  }
  function refresh() {
    var url = buildUrl();
    if(totalsDue()) totalsAt = Date.now();
    else url.searchParams.set('totals', '0');
    fetch(url.toString(), { credentials: 'same-origin' })
      .then(function(r){ return r.ok ? r.json() : null; })
      .then(function(data){
        if(!data || data.ok === false) { setLiveStatus(T.failed, 'error'); return; }
        updateCards(data); updateCharts(data.chartLatest || {}); renderCurrent(data.currentVisitors || []);
        setLiveStatus(cfg.refreshMs > 0 ? T.live : T.updated, 'live');
      })
      .catch(function(){ setLiveStatus(T.failed, 'error'); });
  }

  var refreshMs = Number(cfg.refreshMs || 0);
  var timer = null;
  function tick(){ if(!document.hidden) refresh(); }
  function start(){ if(timer || refreshMs < 1000) return; timer = setInterval(tick, refreshMs); }
  function stop(){ if(timer){ clearInterval(timer); timer = null; } }

  refresh();
  if(refreshMs >= 1000) {
    start();
    document.addEventListener('visibilitychange', function(){
      if(document.hidden){ stop(); setLiveStatus(T.paused, 'paused'); }
      else { refresh(); start(); }
    });
  }
})();
</script>
HTML;
        return str_replace(['__PWNA_NONCE__', '__PWNA_JSON__'], [$nonceAttr, $json], $script);
    }


    protected function renderPageSearchScript() {
        $nonce = $this->getScriptNonceAttribute();
        $script = <<<'HTML'
<script__PWNA_NONCE__>
(function(){
  if(!window.fetch) return;
  function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]||c;});}
  function closeAll(except){document.querySelectorAll('.pwna-pagefinder-results').forEach(function(el){if(el!==except)el.remove();});}
  function endpoint(input){return input.getAttribute('data-pwna-page-search') || './page-search/';}
  function target(input){var form=input.closest('form');return form?form.querySelector('input[name="'+(input.getAttribute('data-pwna-page-target')||'page_id')+'"]'):null;}
  function render(input, rows){
    closeAll();
    if(!rows || !rows.length) return;
    var box=document.createElement('div');
    box.className='pwna-pagefinder-results';
    rows.forEach(function(row){
      var btn=document.createElement('button');
      btn.type='button';
      btn.className='pwna-pagefinder-result';
      btn.innerHTML='<strong>'+esc(row.title || row.path || ('Page #'+row.page_id))+'</strong><span>'+esc(row.path || '')+'</span><em>'+esc(row.template || '')+' · '+esc(row.views || 0)+' views</em>';
      btn.addEventListener('click',function(){var t=target(input);if(t)t.value=row.page_id||'';input.value=row.title||row.path||row.label||'';closeAll();});
      box.appendChild(btn);
    });
    input.parentNode.appendChild(box);
  }
  function init(){ document.querySelectorAll('.pwna-pagefinder').forEach(function(input){
    if(input.dataset.pwnaPageFinderInit==='1')return;
    input.dataset.pwnaPageFinderInit='1';
    var timer=null;
    input.addEventListener('input',function(){
      var q=input.value.trim();
      clearTimeout(timer);
      if(q.length<2){closeAll();return;}
      timer=setTimeout(function(){
        var url=new URL(endpoint(input), window.location.href);
        url.searchParams.set('q', q);
        url.searchParams.set('limit', '10');
        fetch(url.toString(), {credentials:'same-origin'})
          .then(function(r){return r.ok?r.json():null;})
          .then(function(data){if(!data||data.ok===false)return;render(input,data.results||[]);})
          .catch(function(){});
      },180);
    });
    input.addEventListener('focus',function(){ if(input.value.trim().length>=2) input.dispatchEvent(new Event('input')); });
  }); }
  (window.PWNA_inits = window.PWNA_inits || []).push(init);
  init();
  document.addEventListener('click',function(ev){ if(!ev.target.closest('.pwna-pagefinder-label')) closeAll(); });
})();
</script>
HTML;
        return str_replace('__PWNA_NONCE__', $nonce, $script);
    }

    /**
     * Content tab: declining / growing pages and pages nobody visited.
     */
    protected function renderContentInsights(NativeAnalytics $analytics, $rangeSpec, array $filters) {
        $declining = $this->reportData('getPageTrends', [$rangeSpec, 'down', 15, 10, $filters]);
        $growing = $this->reportData('getPageTrends', [$rangeSpec, 'up', 15, 10, $filters]);
        $unvisited = $this->reportData('getPagesWithoutVisits', [$rangeSpec, 50, $filters], true);

        $out = ('<div class="pwna-panel"><h2>' . __('Content insights', __FILE__) . '</h2><p class="pwna-note">')
            . (__('Compares the selected period with the previous period of the same length, and lists published pages that got no visits.', __FILE__) . ' ')
            . (__('Pages need at least 10 views in the busier period to appear in the trend tables. Bot traffic is excluded.', __FILE__) . '</p></div>');
        $out .= '<div class="pwna-grid-2">';
        $out .= $this->renderSimpleTable(__('Declining pages', __FILE__), [
            __('Page', __FILE__),
            __('Previous', __FILE__),
            __('Current', __FILE__),
            __('Change', __FILE__)], $this->mapTrendRows($declining), true);
        $out .= $this->renderSimpleTable(__('Growing pages', __FILE__), [
            __('Page', __FILE__),
            __('Previous', __FILE__),
            __('Current', __FILE__),
            __('Change', __FILE__)], $this->mapTrendRows($growing), true);
        $out .= '</div>';

        $title = __('Pages without visits', __FILE__);
        $note = $unvisited['total'] > 0
            ? sprintf(__('%1$s of %2$s published pages had no visits in this period.', __FILE__), '[[a]]', '[[b]]')
                . ($unvisited['total'] > count($unvisited['rows']) ? ' ' . sprintf(__('Showing the %d most recently modified.', __FILE__), count($unvisited['rows'])) : '')
            : __('Every published page created before this period was visited at least once.', __FILE__);
        if($unvisited['capped']) $note .= (' ' . __('Only the 5,000 most recently modified pages were checked.', __FILE__));
        $note .= (' ' . __('Candidates to update, link better, merge or retire. Pages created during the period are not listed.', __FILE__));

        $rows = [];
        foreach($unvisited['rows'] as $row) {
            $label = '<strong>' . NativeAnalytics::h(strip_tags((string) $row['page_title'])) . '</strong><br><span class="pwna-muted">' . $this->pathLink($row['path']) . '</span>';
            $edit = $row['edit_url'] !== '' ? '<a href="' . NativeAnalytics::h($row['edit_url']) . ('">' . __('Edit', __FILE__) . '</a>') : '';
            $rows[] = [$label, NativeAnalytics::h((string) $row['template']), NativeAnalytics::h($this->formatDate($analytics, $row['modified'])), $edit];
        }
        $table = $this->renderSimpleTable($title, [ __('Page', __FILE__),
            __('Template', __FILE__),
            __('Last modified', __FILE__), ''], $rows, true);
        // Inject the explanatory note under the heading.
        $out .= preg_replace('~</h2>~', '</h2><p class="pwna-note">' . strtr(NativeAnalytics::h($note), ['[[a]]' => $this->num($unvisited['total']), '[[b]]' => $this->num($unvisited['checked'])]) . '</p>', $table, 1);
        return $out;
    }

    protected function mapTrendRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $label = $this->pathLink($row['path']);
            if(!empty($row['page_title'])) {
                $label = '<strong>' . NativeAnalytics::h(strip_tags((string) $row['page_title'])) . '</strong><br><span class="pwna-muted">' . $this->pathLink($row['path']) . '</span>';
            }
            $pct = $row['change_pct'];
            $change = $pct === null
                ? __('new', __FILE__)
                : (($pct > 0 ? '+' : '') . $this->num((float) $pct, 1) . ' %');
            $mapped[] = [$label, $this->num((int) $row['previous']), $this->num((int) $row['current']), $change];
        }
        return $mapped;
    }

    /**
     * System tab: bot-flagged traffic by detection reason.
     */
    protected function renderBotTrafficPanel(array $report) {
        $botHits = (int) ($report['bot_hits'] ?? 0);
        $humanHits = (int) ($report['human_hits'] ?? 0);
        $total = $botHits + $humanHits;
        $share = $total > 0 ? round($botHits / $total * 100, 1) : 0;

        $rows = [];
        foreach($report['rows'] ?? [] as $r) {
            $rows[] = [
                NativeAnalytics::h((string) $r['label']) . ($r['reason'] !== '' ? ' <span class="pwna-muted">' . NativeAnalytics::h((string) $r['reason']) . '</span>' : ''),
                $this->num((int) $r['hits']),
                $this->num((int) $r['sessions']),
                $this->num((int) $r['events']),
            ];
        }
        $table = $this->renderSimpleTable(__('Bot traffic', __FILE__), [
            __('Detection reason', __FILE__),
            __('Pageviews', __FILE__),
            __('Sessions', __FILE__),
            __('Events', __FILE__)], $rows);
        $note = $botHits > 0
            ? sprintf(__('%1$s flagged pageviews in this period (%2$s %% of recorded pageviews). These are kept for review but excluded from all reports.', __FILE__), '[[a]]', '[[b]]')
            : __('No flagged bot traffic in this period. Known crawlers are filtered before they are recorded and are not counted here.', __FILE__);
        return preg_replace('~</h2>~', '</h2><p class="pwna-note">' . strtr(NativeAnalytics::h($note), ['[[a]]' => $this->num($botHits), '[[b]]' => $this->numTrim($share)]) . '</p>', $table, 1);
    }

    protected function mapTopPages(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $pageLabel = $this->pathLink($row['path']);
            if(!empty($row['page_title'])) {
                $pageLabel = '<strong>' . NativeAnalytics::h(strip_tags((string) $row['page_title'])) . '</strong><br><span class="pwna-muted">' . $this->pathLink($row['path']) . '</span>'; 
            }
            $mapped[] = [$pageLabel, $this->num((int) $row['views']), $this->num((int) $row['uniques']), $this->num((int) $row['sessions'])];
        }
        return $mapped;
    }

    protected function mapSessionPageRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $pageLabel = $this->pathLink($row['path']);
            if(!empty($row['page_title'])) {
                $pageLabel = '<strong>' . NativeAnalytics::h(strip_tags((string) $row['page_title'])) . '</strong><br><span class="pwna-muted">' . $this->pathLink($row['path']) . '</span>'; 
            }
            $mapped[] = [$pageLabel, $this->num((int) ($row['sessions'] ?? 0))];
        }
        return $mapped;
    }

    protected function mapCampaignRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $mapped[] = [
                '<span class="pwna-break">' . NativeAnalytics::h((string) ($row['label'] ?? '—')) . '</span>',
                $this->num((int) ($row['views'] ?? 0)),
                $this->num((int) ($row['uniques'] ?? 0)),
                $this->num((int) ($row['sessions'] ?? 0)),
            ];
        }
        return $mapped;
    }

    protected function mapSessionRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $label = (string) ($row['label'] ?? '');
            if($label === '') $label = '—';
            $mapped[] = [
                '<span class="pwna-break">' . NativeAnalytics::h($label) . '</span>',
                $this->num((int) ($row['sessions'] ?? 0)),
                $this->num((int) ($row['uniques'] ?? 0)),
            ];
        }
        return $mapped;
    }

    protected function map404Rows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $mapped[] = [
                '<span class="pwna-break">' . NativeAnalytics::h($row['path']) . '</span>',
                $this->num((int) $row['views']),
                $this->num((int) $row['uniques']),
            ];
        }
        return $mapped;
    }

    protected function mapGenericRows(array $rows, $field = 'label') {
        $mapped = [];
        foreach($rows as $row) {
            $label = isset($row[$field]) ? $row[$field] : ($row['label'] ?? '—');
            $mapped[] = [NativeAnalytics::h((string) $label), $this->num((int) ($row['views'] ?? 0))];
        }
        return $mapped;
    }




protected function renderEventHelperPanel() {
    $copyTexts = ' data-pwna-copied="' .
        NativeAnalytics::h(__('Copied', __FILE__)) . '" data-pwna-copy-failed="' .
        NativeAnalytics::h(__('Copying failed', __FILE__)) . '"';
    $linkSnippet = ('<a href="/kontakt/" data-pwna-event="cta_contact" data-pwna-group="custom" data-pwna-label="Hero contact CTA">' . __('Contact', __FILE__) . '</a>');
    $buttonSnippet = ('<button type="button" data-pwna-event="cta_demo" data-pwna-group="custom" data-pwna-label="Homepage demo button">' . __('Demo', __FILE__) . '</button>');
    $generatedDefault = ('<a href="/kontakt/" data-pwna-event="cta_contact" data-pwna-group="custom" data-pwna-label="Hero contact CTA">' . __('Contact', __FILE__) . '</a>');

    $html = '<div class="pwna-panel pwna-helper-panel">';
    $html .= ('<h2>' . __('Tracking helper', __FILE__) . '</h2>');
    $html .= ('<p class="pwna-note">' . __('Use these examples and the generator below when you want custom CTA buttons or other important actions to appear in the', __FILE__) . ' <strong>' .
        __('Engagement', __FILE__) . '</strong> tab.</p>');
    $html .= '<div class="pwna-helper-inner">';
    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('1. Add a custom CTA to a link', __FILE__) . '</h3>');
    $html .= ('<p class="pwna-note">' . __('Good for hero buttons, contact links, pricing CTAs, booking links, demo requests and similar actions.', __FILE__) . '</p>');
    $html .= ('<div class="pwna-code-row"><span class="pwna-copy-note">' . __('Copy-paste example', __FILE__) . '</span><button type="button" class="pwna-secondary-btn pwna-copy-btn"' . $copyTexts . ' data-pwna-copy-target="#pwna-code-link">' .
        __('Copy', __FILE__) . '</button></div>');
    $html .= '<pre class="pwna-code" id="pwna-code-link"><code>' . NativeAnalytics::h($linkSnippet) . '</code></pre>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('2. Add a custom CTA to a button', __FILE__) . '</h3>');
    $html .= ('<p class="pwna-note">' . __('Useful for JS buttons, modal openers, AJAX actions, tabs, configurators and other buttons that do not behave like normal links.', __FILE__) . '</p>');
    $html .= ('<div class="pwna-code-row"><span class="pwna-copy-note">' . __('Copy-paste example', __FILE__) . '</span><button type="button" class="pwna-secondary-btn pwna-copy-btn"' . $copyTexts . ' data-pwna-copy-target="#pwna-code-button">' .
        __('Copy', __FILE__) . '</button></div>');
    $html .= '<pre class="pwna-code" id="pwna-code-button"><code>' . NativeAnalytics::h($buttonSnippet) . '</code></pre>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-grid">';
    $html .= '<div class="pwna-helper-block pwna-generator" data-pwna-generator="1">';
    $html .= ('<h3>' . __('Mini snippet generator', __FILE__) . '</h3>');
    $html .= ('<p class="pwna-note">' . __('Fill in the fields below and the module will build a ready-to-paste HTML snippet for your templates.', __FILE__) . '</p>');
    $html .= '<div class="pwna-gen-grid">';
    $html .= ('<label class="pwna-field"><span>' . __('Element type', __FILE__) . '</span><select data-pwna-gen="element"><option value="a">' .
        __('Link', __FILE__) . '</option><option value="button">' .
        __('Button', __FILE__) . '</option></select></label>');
    $html .= ('<label class="pwna-field"><span>' . __('Visible text', __FILE__) . '</span><input type="text" value="Contact" data-pwna-gen="text"></label>');
    $html .= ('<label class="pwna-field"><span>' . __('Target URL', __FILE__) . '</span><input type="text" value="/kontakt/" data-pwna-gen="href"></label>');
    $html .= ('<label class="pwna-field"><span>' . __('Button type', __FILE__) . '</span><select data-pwna-gen="button-type"><option value="button">button</option><option value="submit">submit</option></select></label>');
    $html .= ('<label class="pwna-field"><span>' . __('Event name', __FILE__) . '</span><input type="text" value="cta_contact" data-pwna-gen="event"></label>');
    $html .= ('<label class="pwna-field"><span>' . __('Group', __FILE__) . '</span><input type="text" value="custom" data-pwna-gen="group"></label>');
    $html .= ('<label class="pwna-field pwna-span-all"><span>' . __('Label shown in analytics', __FILE__) . '</span><input type="text" value="Hero contact CTA" data-pwna-gen="label"></label>');
    $html .= '</div>';
    $html .= ('<div class="pwna-helper-actions"><button type="button" class="pwna-secondary-btn" data-pwna-generate="1">' . __('Generate snippet', __FILE__) . '</button><button type="button" class="pwna-secondary-btn pwna-copy-btn"' . $copyTexts . ' data-pwna-copy-target="#pwna-generated-code">' .
        __('Copy generated', __FILE__) . '</button></div>');
    $html .= ('<div class="pwna-generated-wrap"><span class="pwna-copy-note">' . __('Generated HTML snippet', __FILE__) . '</span><pre class="pwna-code" id="pwna-generated-code"><code>') . NativeAnalytics::h($generatedDefault) . '</code></pre></div>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('What each attribute means', __FILE__) . '</h3>');
    $html .= '<ul class="pwna-list">';
    $html .= ('<li><code>data-pwna-event</code> ' . __('= internal action name, for example', __FILE__) . ' <code>cta_contact</code>, <code>cta_demo</code>, <code>cta_book</code></li>');
    $html .= ('<li><code>data-pwna-group</code> ' . __('= action group, for example', __FILE__) . ' <code>custom</code>, <code>lead</code>, <code>sales</code>, <code>navigation</code></li>');
    $html .= ('<li><code>data-pwna-label</code> ' . __('= readable label shown in analytics, for example', __FILE__) . ' <code>Hero contact CTA</code></li>');
    $html .= '</ul>';
    $html .= '</div>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-grid">';
    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('Where to add it', __FILE__) . '</h3>');
    $html .= '<ul class="pwna-list">';
    $html .= ('<li>' . __('Directly in your template markup, for example in', __FILE__) . ' <code>_main.php</code>, <code>home.php</code> ' .
        __('or a section include.', __FILE__) . '</li>');
    $html .= ('<li>' . __('On links and buttons inside repeaters, blocks, hero sections or cards.', __FILE__) . '</li>');
    $html .= ('<li>' . __('On important conversion actions only, so the Engagement tab stays clean and useful.', __FILE__) . '</li>');
    $html .= '</ul>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('Auto-tracked already', __FILE__) . '</h3>');
    $html .= '<ul class="pwna-list">';
    $html .= ('<li>' . __('Form submissions', __FILE__) . '</li>');
    $html .= ('<li>' . __('File downloads such as PDF, DOCX, XLSX, ZIP and CSV', __FILE__) . '</li>');
    $html .= '<li><code>tel:</code> clicks</li>';
    $html .= '<li><code>mailto:</code> clicks</li>';
    $html .= ('<li>' . __('Outbound link clicks', __FILE__) . '</li>');
    $html .= '</ul>';
    $html .= '</div>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-grid">';
    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('Tips for cleaner reports', __FILE__) . '</h3>');
    $html .= '<ul class="pwna-list">';
    $html .= ('<li>' . __('Use short and consistent event names such as', __FILE__) . ' <code>cta_contact</code>, <code>cta_offer</code>, <code>cta_buy</code>.</li>');
    $html .= ('<li>' . __('Use labels for placement details, for example', __FILE__) . ' <code>Footer contact CTA</code>, <code>Sidebar demo CTA</code>.</li>');
    $html .= ('<li>' . __('Avoid tracking every tiny click. Track actions that actually matter for leads, sales or engagement.', __FILE__) . '</li>');
    $html .= '</ul>';
    $html .= '</div>';

    $html .= '<div class="pwna-helper-block">';
    $html .= ('<h3>' . __('Recommended naming pattern', __FILE__) . '</h3>');
    $html .= '<ul class="pwna-list">';
    $html .= ('<li><code>cta_*</code> ' . __('for important call-to-action clicks', __FILE__) . '</li>');
    $html .= ('<li><code>lead_*</code> ' . __('for lead generation actions', __FILE__) . '</li>');
    $html .= ('<li><code>sales_*</code> ' . __('for product and checkout actions', __FILE__) . '</li>');
    $html .= ('<li><code>nav_*</code> ' . __('for strategic navigation clicks you want to monitor', __FILE__) . '</li>');
    $html .= '</ul>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '</div>';
    return $html;
}

protected function renderEventCards(array $all, array $forms, array $downloads, array $contacts, array $navigation) {
        $cards = [
            [ __('Tracked actions', __FILE__), (int) ($all['events'] ?? 0)],
            [ __('Form submits', __FILE__), (int) ($forms['events'] ?? 0)],
            [ __('Downloads', __FILE__), (int) ($downloads['events'] ?? 0)],
            [ __('Contact clicks', __FILE__), (int) ($contacts['events'] ?? 0)],
            [ __('Outbound clicks', __FILE__), (int) ($navigation['events'] ?? 0)],
        ];
        $out = '<div class="pwna-cards">';
        foreach($cards as $card) {
            $out .= '<div class="pwna-card"><div class="pwna-card-label">' . NativeAnalytics::h($card[0]) . '</div><div class="pwna-card-value">' . $this->num((int) $card[1]) . '</div></div>';
        }
        $out .= '</div>';
        return $out;
    }

    protected function mapEventRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $primary = (string) (($row['event_label'] ?? '') ?: ($row['event_name'] ?? 'event'));
            $label = '<strong>' . NativeAnalytics::h($primary) . '</strong>';
            $meta = (string) ($row['event_group'] ?? 'custom');
            if(!empty($row['event_target'])) $meta .= ' · ' . (string) $row['event_target'];
            $label .= '<br><span class="pwna-muted pwna-break">' . NativeAnalytics::h($meta) . '</span>';
            $mapped[] = [$label, $this->num((int) ($row['events'] ?? 0)), $this->num((int) ($row['uniques'] ?? 0)), $this->num((int) ($row['sessions'] ?? 0))];
        }
        return $mapped;
    }

    protected function mapEventRowsCompact(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $primary = (string) (($row['event_label'] ?? '') ?: ($row['event_name'] ?? 'event'));
            $label = '<strong>' . NativeAnalytics::h($primary) . '</strong>';
            if(!empty($row['event_target'])) $label .= '<br><span class="pwna-muted pwna-break">' . NativeAnalytics::h((string) $row['event_target']) . '</span>';
            $mapped[] = [$label, $this->num((int) ($row['events'] ?? 0)), $this->num((int) ($row['sessions'] ?? 0))];
        }
        return $mapped;
    }

    protected function mapEventTargetRows(array $rows) {
        $mapped = [];
        foreach($rows as $row) {
            $mapped[] = [
                '<span class="pwna-break">' . NativeAnalytics::h((string) ($row['event_target'] ?? '—')) . '</span>',
                NativeAnalytics::h((string) ($row['event_group'] ?? 'custom')),
                $this->num((int) ($row['events'] ?? 0)),
                $this->num((int) ($row['sessions'] ?? 0)),
            ];
        }
        return $mapped;
    }



    protected function renderHelperToolsScript() {
        $nonceAttr = $this->getScriptNonceAttribute();
        $script = <<<'HTML'
<script__PWNA_NONCE__>
(function(){
  function escAttr(v){
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }
  function safeEvent(v){
    v = String(v == null ? '' : v).trim().toLowerCase().replace(/\s+/g, '_').replace(/[^a-z0-9_\-]/g, '');
    return v || 'cta_custom';
  }
  function copyText(text){
    if(navigator.clipboard && navigator.clipboard.writeText){
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function(resolve, reject){
      try {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'absolute';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        resolve();
      } catch(err) {
        reject(err);
      }
    });
  }
  function initCopyButtons(){
    document.querySelectorAll('.pwna-copy-btn').forEach(function(btn){
      if(btn.dataset.pwnaInitCopy === '1') return;
      btn.dataset.pwnaInitCopy = '1';
      btn.addEventListener('click', function(){
        var sel = btn.getAttribute('data-pwna-copy-target');
        var target = sel ? document.querySelector(sel) : null;
        if(!target) return;
        var code = target.querySelector('code');
        var text = (code ? code.textContent : target.textContent) || '';
        var original = btn.textContent;
        copyText(text.trim()).then(function(){
          btn.textContent = btn.getAttribute('data-pwna-copied') || '✓';
          setTimeout(function(){ btn.textContent = original; }, 1200);
        }).catch(function(){
          btn.textContent = btn.getAttribute('data-pwna-copy-failed') || '✗';
          setTimeout(function(){ btn.textContent = original; }, 1200);
        });
      });
    });
  }
  function initGenerators(){
    document.querySelectorAll("[data-pwna-generator='1']").forEach(function(box){
      if(box.dataset.pwnaInitGen === '1') return;
      box.dataset.pwnaInitGen = '1';
      function field(name){
        return box.querySelector("[data-pwna-gen='" + name + "']");
      }
      function build(){
        var element = (field('element') && field('element').value) || 'a';
        var text = (field('text') && field('text').value) || 'CTA';
        var href = (field('href') && field('href').value) || '/kontakt/';
        var buttonType = (field('button-type') && field('button-type').value) || 'button';
        var eventName = safeEvent(field('event') && field('event').value);
        var group = ((field('group') && field('group').value) || 'custom').trim() || 'custom';
        var label = ((field('label') && field('label').value) || text).trim() || text;
        var attrs = ' data-pwna-event="' + escAttr(eventName) + '" data-pwna-group="' + escAttr(group) + '" data-pwna-label="' + escAttr(label) + '"';
        var snippet = '';
        if(element === 'button') {
          snippet = '<button type="' + escAttr(buttonType) + '"' + attrs + '>' + text + '</button>';
        } else {
          snippet = '<a href="' + escAttr(href) + '"' + attrs + '>' + text + '</a>';
        }
        var out = box.querySelector('#pwna-generated-code code');
        if(out) out.textContent = snippet;
      }
      box.querySelectorAll('input,select').forEach(function(el){
        el.addEventListener('input', build);
        el.addEventListener('change', build);
      });
      var genBtn = box.querySelector("[data-pwna-generate='1']");
      if(genBtn) genBtn.addEventListener('click', build);
      build();
    });
  }
  function getStore(){
    try { return window.sessionStorage; } catch(e) { return null; }
  }
  function readStored(key) {
    var store = getStore();
    if(!store || !key) return '';
    try { return String(store.getItem(key) || ''); } catch(e) { return ''; }
  }
  function writeStored(key, value) {
    var store = getStore();
    if(!store || !key) return;
    try { store.setItem(key, String(value || '')); } catch(e) {}
  }
  function applyEngagementView(view){
    view = view === 'helper' ? 'helper' : 'metrics';
    document.querySelectorAll('[data-pwna-engage-switch]').forEach(function(link){
      var active = link.getAttribute('data-pwna-engage-switch') === view;
      link.classList.toggle('is-active', active);
      link.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    document.querySelectorAll('[data-pwna-engage-panel]').forEach(function(panel){
      panel.hidden = panel.getAttribute('data-pwna-engage-panel') !== view;
    });
  }
  function updateUrlParam(name, value) {
    if(!window.history || !window.history.replaceState) return;
    try {
      var url = new URL(window.location.href);
      if(value) url.searchParams.set(name, value);
      else url.searchParams.delete(name);
      window.history.replaceState({}, document.title, url.toString());
    } catch(e) {}
  }
  function initEngagementSwitch(){
    var explicit = '';
    try {
      explicit = new URL(window.location.href).searchParams.get('engage_view') || '';
    } catch(e) {}
    var initial = explicit || readStored('pwna:engagement-view') || 'metrics';
    applyEngagementView(initial);
    document.querySelectorAll('[data-pwna-engage-input="1"]').forEach(function(input){ input.value = initial; });
    document.querySelectorAll('[data-pwna-engage-switch]').forEach(function(btn){
      if(btn.dataset.pwnaInitEngage === '1') return;
      btn.dataset.pwnaInitEngage = '1';
      btn.addEventListener('click', function(){
        var view = btn.getAttribute('data-pwna-engage-switch') || 'metrics';
        writeStored('pwna:engagement-view', view);
        updateUrlParam('tab', 'engagement');
        updateUrlParam('engage_view', view === 'helper' ? 'helper' : 'metrics');
        document.querySelectorAll('[data-pwna-engage-input="1"]').forEach(function(input){ input.value = view; });
        applyEngagementView(view);
      });
    });
  }
  function initAdaptiveTooltips(){
    var tip = document.getElementById('pwna-floating-tip');
    if(!tip){
      tip = document.createElement('div');
      tip.id = 'pwna-floating-tip';
      tip.className = 'pwna-floating-tip';
      tip.hidden = true;
      tip.innerHTML = '<div class="pwna-floating-tip-inner"></div><div class="pwna-floating-tip-arrow"></div>';
      document.body.appendChild(tip);
    }
    var inner = tip.querySelector('.pwna-floating-tip-inner');
    var active = null;
    function getHtml(el){
      if(!el) return '';
      if(el.classList.contains('pwna-help-tip')){
        var bubble = el.querySelector('.pwna-help-tip-bubble');
        return bubble ? bubble.innerHTML : '';
      }
      if(el.classList.contains('pwna-button-tip')){
        return escAttr(el.getAttribute('data-pwna-tip') || '').replace(/\r\n|\r|\n/g, '<br>');
      }
      return '';
    }
    function pickSide(rect, tw, th){
      var margin = 12;
      var spaces = {
        top: rect.top - margin,
        bottom: window.innerHeight - rect.bottom - margin,
        left: rect.left - margin,
        right: window.innerWidth - rect.right - margin
      };
      if(spaces.bottom >= th + 14) return 'bottom';
      if(spaces.top >= th + 14) return 'top';
      if(spaces.right >= tw + 14) return 'right';
      if(spaces.left >= tw + 14) return 'left';
      var best = 'bottom';
      var bestVal = spaces.bottom;
      Object.keys(spaces).forEach(function(key){ if(spaces[key] > bestVal){ best = key; bestVal = spaces[key]; } });
      return best;
    }
    function place(){
      if(!active || tip.hidden) return;
      var rect = active.getBoundingClientRect();
      var margin = 8;
      var tw = tip.offsetWidth;
      var th = tip.offsetHeight;
      var side = pickSide(rect, tw, th);
      var left = 0, top = 0, arrowX = tw / 2, arrowY = th / 2;
      if(side === 'bottom' || side === 'top'){
        left = rect.left + (rect.width / 2) - (tw / 2);
        left = Math.max(margin, Math.min(left, window.innerWidth - tw - margin));
        arrowX = Math.max(14, Math.min((rect.left + rect.width / 2) - left, tw - 14));
        top = side === 'bottom' ? rect.bottom + 12 : rect.top - th - 12;
        top = Math.max(margin, Math.min(top, window.innerHeight - th - margin));
      } else {
        top = rect.top + (rect.height / 2) - (th / 2);
        top = Math.max(margin, Math.min(top, window.innerHeight - th - margin));
        arrowY = Math.max(14, Math.min((rect.top + rect.height / 2) - top, th - 14));
        left = side === 'right' ? rect.right + 12 : rect.left - tw - 12;
        left = Math.max(margin, Math.min(left, window.innerWidth - tw - margin));
      }
      tip.dataset.side = side;
      tip.style.left = left + 'px';
      tip.style.top = top + 'px';
      tip.style.setProperty('--pwna-arrow-x', arrowX + 'px');
      tip.style.setProperty('--pwna-arrow-y', arrowY + 'px');
    }
    function show(el){
      var html = getHtml(el);
      if(!html) return;
      active = el;
      inner.innerHTML = html;
      tip.hidden = false;
      el.classList.add('pwna-tip-managed');
      place();
    }
    function hide(el){
      if(el) el.classList.add('pwna-tip-managed');
      if(active && el && active !== el) return;
      active = null;
      tip.hidden = true;
      tip.removeAttribute('data-side');
    }
    function bind(el){
      if(!el || el.dataset.pwnaTipInit === '1') return;
      el.dataset.pwnaTipInit = '1';
      el.classList.add('pwna-tip-managed');
      el.addEventListener('mouseenter', function(){ show(el); });
      el.addEventListener('focus', function(){ show(el); });
      el.addEventListener('mouseleave', function(){ hide(el); });
      el.addEventListener('blur', function(){ hide(el); });
    }
    document.querySelectorAll('.pwna-help-tip, .pwna-button-tip').forEach(bind);
    window.addEventListener('scroll', place, {passive:true});
    window.addEventListener('resize', place);
  }
  function triggerChange(el){
    if(!el) return;
    if(typeof Event === 'function') el.dispatchEvent(new Event('change', {bubbles:true}));
    else {
      var ev = document.createEvent('Event');
      ev.initEvent('change', true, true);
      el.dispatchEvent(ev);
    }
  }
  function goalField(form, name){
    return form ? form.querySelector('[name="' + name + '"]') : null;
  }
  function setGoalField(form, name, value){
    var el = goalField(form, name);
    if(el) el.value = value == null ? '' : String(value);
  }
  function setGoalType(form, type){
    var el = form ? form.querySelector('[data-pwna-goal-type]') : null;
    if(el){ el.value = type === 'page' ? 'page' : 'event'; triggerChange(el); }
  }
  function applyGoalSectionVisibility(form){
    if(!form) return;
    var typeEl = form.querySelector('[data-pwna-goal-type]');
    var type = typeEl && typeEl.value === 'page' ? 'page' : 'event';
    var eventSection = form.querySelector('[data-pwna-goal-event-section]');
    var pageSection = form.querySelector('[data-pwna-goal-page-section]');
    if(eventSection) eventSection.hidden = type !== 'event';
    if(pageSection) pageSection.hidden = type !== 'page';
  }
  function applyGoalPreset(form, preset){
    if(!form || !preset) return;
    var data = {
      contact_form: {title:'Contact form submitted', type:'event', group:'form', name:'form_submit', label:'', target:'', path:'', base:'sessions'},
      lead_cta: {title:'Lead / CTA button clicked', type:'event', group:'lead', name:'cta_contact', label:'', target:'', path:'', base:'sessions'},
      download: {title:'File downloaded', type:'event', group:'download', name:'download_file', label:'', target:'', path:'', base:'sessions'},
      contact_click: {title:'Phone or email clicked', type:'event', group:'contact', name:'', label:'', target:'', path:'', base:'sessions'},
      thank_you: {title:'Thank-you page reached', type:'page', group:'', name:'', label:'', target:'', path:'/thank-you/', base:'sessions'}
    }[preset];
    if(!data) return;
    setGoalType(form, data.type);
    setGoalField(form, 'title', data.title);
    setGoalField(form, 'event_group', data.group);
    setGoalField(form, 'event_name', data.name);
    setGoalField(form, 'event_label_contains', data.label);
    setGoalField(form, 'event_target_contains', data.target);
    setGoalField(form, 'path_contains', data.path);
    setGoalField(form, 'conversion_base', data.base);
  }
  function initGoalForms(){
    document.querySelectorAll('[data-pwna-goal-form="1"]').forEach(function(form){
      if(form.dataset.pwnaGoalInit === '1') return;
      form.dataset.pwnaGoalInit = '1';
      var typeEl = form.querySelector('[data-pwna-goal-type]');
      if(typeEl) typeEl.addEventListener('change', function(){ applyGoalSectionVisibility(form); });
      var preset = form.querySelector('[data-pwna-goal-preset]');
      if(preset) preset.addEventListener('change', function(){ applyGoalPreset(form, preset.value); });
      var eventSelect = form.querySelector('[data-pwna-goal-event-select]');
      if(eventSelect) eventSelect.addEventListener('change', function(){
        var opt = eventSelect.options[eventSelect.selectedIndex];
        if(!opt || !eventSelect.value) return;
        setGoalType(form, 'event');
        var group = opt.getAttribute('data-event-group') || '';
        var name = opt.getAttribute('data-event-name') || '';
        var label = opt.getAttribute('data-event-label') || '';
        var target = opt.getAttribute('data-event-target') || '';
        var titleEl = goalField(form, 'title');
        if(titleEl && !titleEl.value) setGoalField(form, 'title', label || name || 'Tracked event goal');
        setGoalField(form, 'event_group', group);
        setGoalField(form, 'event_name', name);
        setGoalField(form, 'event_label_contains', label);
        setGoalField(form, 'event_target_contains', target);
      });
      var pageSelect = form.querySelector('[data-pwna-goal-page-select]');
      if(pageSelect) pageSelect.addEventListener('change', function(){
        var opt = pageSelect.options[pageSelect.selectedIndex];
        var path = opt ? (opt.getAttribute('data-path') || pageSelect.value || '') : '';
        if(!path) return;
        setGoalType(form, 'page');
        var titleEl = goalField(form, 'title');
        if(titleEl && !titleEl.value) setGoalField(form, 'title', 'Page reached: ' + path);
        setGoalField(form, 'path_contains', path);
      });
      applyGoalSectionVisibility(form);
    });
  }
  function init(){
    initCopyButtons();
    initGenerators();
    initEngagementSwitch();
    initAdaptiveTooltips();
    initGoalForms();
  }
  (window.PWNA_inits = window.PWNA_inits || []).push(init);
  if(document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
</script>
HTML;
        return str_replace('__PWNA_NONCE__', $nonceAttr, $script);
    }

    protected function buildFilterLabel(array $filters) {
        $parts = [];
        if(!empty($filters['page_id'])) $parts[] = (__('page ID', __FILE__) . ' ') . (int) $filters['page_id'];
        if(!empty($filters['template'])) $parts[] = 'template ' . (string) $filters['template'];
        return $parts ? implode(', ', $parts) : __('All pages and templates', __FILE__);
    }

    protected function relativeTime($datetime) {
        $ts = strtotime((string) $datetime);
        if(!$ts) return '—';
        $diff = max(0, time() - $ts);
        if($diff < 60) return $diff . 's ago';
        if($diff < 3600) return floor($diff / 60) . 'm ago';
        return floor($diff / 3600) . 'h ago';
    }
}
