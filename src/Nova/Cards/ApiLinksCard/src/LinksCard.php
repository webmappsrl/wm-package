<?php

declare(strict_types=1);

namespace Wm\WmPackage\Nova\Cards\ApiLinksCard;

use Laravel\Nova\Card;

/**
 * Un elenco di collegamenti dentro una card di Nova, con il titolo deciso da chi la monta
 * (oc:9159). Senza titolo il componente ne mostra uno suo, «API Links», per non cambiare niente
 * alle card che esistevano prima.
 *
 * Vive nella cartella di `ApiLinksCard` e nel suo namespace di proposito: quella classe è
 * istanziata da decine di file sparsi fra il package e gli shard, e rinominare cartella o
 * namespace li romperebbe tutti al primo aggiornamento del package.
 */
class LinksCard extends Card
{
    public $component = 'api-links-card';

    public $width = '1/3';

    public $onlyOnDetail = true;

    /**
     * Dichiarata qui e in nessun altro posto: una seconda `$links` in una sottoclasse resterebbe
     * invisibile a questa serializzazione, e la card si disegnerebbe vuota senza errori.
     *
     * @var array<int, array{label: string, url: string}>
     */
    protected array $links;

    /** @param array<int, array{label: string, url: string}> $links */
    public function __construct(array $links = [], protected ?string $heading = null)
    {
        $this->links = $links;
    }

    public function addLink(string $label, string $url): static
    {
        $this->links[] = ['label' => $label, 'url' => $url];

        return $this;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return array_merge(parent::jsonSerialize(), [
            'links' => $this->links,
            'heading' => $this->heading,
        ]);
    }
}
