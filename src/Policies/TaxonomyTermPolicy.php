<?php

namespace Wm\WmPackage\Policies;

/**
 * Anche i termini di tassonomia sono tassonomie: valgono le regole di `TaxonomyPolicy`, cioè il permesso
 * `view-taxonomies` in lettura, con la scrittura ferma all'`Administrator` (oc:9158). Prima di oc:9158 questa policy apriva la lettura a chiunque e
 * la scrittura al solo `Administrator`, e non la registrava nessuno.
 */
class TaxonomyTermPolicy extends TaxonomyPolicy {}
