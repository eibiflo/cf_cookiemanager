<?php

declare(strict_types=1);

use CodingFreaks\CfCookiemanager\Widgets\Provider\ConsentTrackingDataProvider;
use CodingFreaks\CfCookiemanager\Widgets\Provider\ConsentTrackingDonutAcceptTypes;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use TYPO3\CMS\Dashboard\WidgetRegistry;
use TYPO3\CMS\Dashboard\Widgets\BarChartWidget;
use TYPO3\CMS\Dashboard\Widgets\DoughnutChartWidget;

/**
 * The dashboard widgets are registered here and not in Services.yaml because EXT:dashboard is optional:
 * a service whose class is missing breaks the whole container.
 */
return static function (ContainerConfigurator $configurator, ContainerBuilder $containerBuilder): void {
    if (!$containerBuilder->hasDefinition(WidgetRegistry::class)) {
        return;
    }

    $services = $configurator->services()->defaults()->autowire()->autoconfigure();

    // The identifiers are stored in the dashboards of the backend users, do not rename them
    $services->set('dashboard.widget.consentTrackingDonutAcceptTypes', DoughnutChartWidget::class)
        ->arg('$dataProvider', new Reference(ConsentTrackingDonutAcceptTypes::class))
        ->tag('dashboard.widget', [
            'identifier' => 'consentTrackingDonutAcceptTypes',
            'groupNames' => 'general',
            'title' => 'Consent Tracking,  accept types',
            'description' => 'Shows the amount of users who accepted the cookie types (necessary, custom, all)',
            'iconIdentifier' => 'content-widget-chart-pie',
            'height' => 'medium',
        ]);

    $services->set('dashboard.widget.consentTracking', BarChartWidget::class)
        ->arg('$dataProvider', new Reference(ConsentTrackingDataProvider::class))
        ->arg('$options', ['refreshAvailable' => true])
        ->tag('dashboard.widget', [
            'identifier' => 'consentTracking',
            'groupNames' => 'general',
            'title' => 'Cookie Consent Tracking',
            'description' => 'Optin/Optout Tracking',
            'iconIdentifier' => 'content-widget-chart-bar',
            'height' => 'medium',
            'width' => 'medium',
        ]);
};
