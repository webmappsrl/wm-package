import DetailField from './components/DetailField.vue';
import EcTrackMapDetailField from './components/EcTrackMapDetailField.vue';
import FormField from './components/FormField.vue';
import IndexField from './components/IndexField.vue';
import LayerMapCard from './components/LayerMapCard.vue';

Nova.booting((app) => {
    app.component('detail-feature-collection-map', DetailField);
    app.component('form-feature-collection-map', FormField);
    app.component('index-feature-collection-map', IndexField);
    // La mappa della traccia, con «Aggiungi EC POI» nel dettaglio (oc:9231). Form e index sono quelli comuni.
    app.component('detail-ec-track-map', EcTrackMapDetailField);
    app.component('form-ec-track-map', FormField);
    app.component('index-ec-track-map', IndexField);
    // Card per mettere la mappa di un layer dove un Field non va, es. una Dashboard (oc:9040)
    app.component('layer-map-card', LayerMapCard);
});
