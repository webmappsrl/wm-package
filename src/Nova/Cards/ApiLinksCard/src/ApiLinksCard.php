<?php

declare(strict_types=1);

namespace Wm\WmPackage\Nova\Cards\ApiLinksCard;

/**
 * I collegamenti alle API nella detail view. Da oc:9159 è una `LinksCard` con il titolo fissato:
 * le card che la estendono non sono cambiate, e continuano a vedersi «API Links».
 */
class ApiLinksCard extends LinksCard
{
    /** @param array<int, array{label: string, url: string}> $links */
    public function __construct(array $links = [])
    {
        parent::__construct($links, 'API Links');
    }
}
