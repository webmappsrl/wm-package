<template>
    <div ref="keydownRoot" class="feature-collection-map-container" tabindex="-1" @keydown.esc="closePopup">
        <!-- Loading overlay -->
        <div v-if="isLoading" class="loading-overlay">
            <div class="loading-spinner"></div>
            <p class="loading-text">Caricamento mappa...</p>
        </div>

        <div class="map-wrapper">
            <div ref="mapContainer" class="map-container" :class="{ 'map-loading': isLoading }"></div>

            <!-- Comandi di chi riusa la mappa, in alto a destra (oc:9231). -->
            <div v-if="$slots['map-controls']" class="map-controls">
                <slot name="map-controls" />
            </div>

            <div v-if="legend && legend.length" class="map-legend" data-test="map-legend">
                <div v-for="(item, i) in legend" :key="i" class="map-legend-item">
                    <span class="map-legend-sample"
                        :style="{ borderTopColor: item.color, borderTopStyle: item.dash ? 'dashed' : 'solid' }"></span>
                    <span class="map-legend-label">{{ item.label }}</span>
                </div>
            </div>
        </div>

        <!-- oc:8742: dati tecnici sotto la mappa, sopra il profilo altimetrico -->
        <dl v-if="technicalDataItems.length" class="map-technical-data" data-test="map-technical-data">
            <div v-for="(row, i) in technicalDataItems" :key="i" class="map-technical-data-row">
                <dt class="map-technical-data-label">{{ row.label }}</dt>
                <dd class="map-technical-data-value">{{ row.value }}</dd>
            </div>
        </dl>

        <div v-if="enableSlopeChart && selectedTrackForChart" class="slope-chart-container">
            <SlopeChart ref="slopeChartRef" :track="selectedTrackForChart" @hover="onSlopeHover" />
        </div>

        <!-- Screenshot button - nascosto quando enableScreenshot è attivo (screenshot automatico) -->

        <!-- Tooltip overlay -->
        <div ref="tooltipElement" class="map-tooltip" v-show="tooltipVisible">
            {{ tooltipText }}
        </div>

        <!-- Default Popup - simple with name and link (only if no custom popup component) -->
        <Teleport to="body">
            <div v-if="showPopup && !popupComponent" class="fixed inset-0 z-[60] flex items-center justify-center p-4"
                role="dialog" aria-modal="true">
                <div
                    class="relative z-20 bg-white dark:bg-gray-800 rounded-lg shadow-xl overflow-hidden w-full max-w-md">
                    <!-- Header -->
                    <div class="bg-primary-500 dark:bg-primary-600 px-6 py-4">
                        <h3 class="text-lg font-semibold text-white">{{ popupTitle }}</h3>
                    </div>

                    <!-- Content -->
                    <div class="px-6 py-4">
                        <p class="text-gray-600 dark:text-gray-300 text-sm">
                            Clicca sul pulsante per visualizzare i dettagli.
                        </p>
                    </div>

                    <!-- Footer with buttons -->
                    <div
                        class="px-6 py-4 bg-gray-100 dark:bg-gray-700 flex justify-end items-center gap-3 border-t border-gray-200 dark:border-gray-600">
                        <button type="button" @click="closePopup"
                            style="background: white; color: #333; border: 1px solid #ccc; padding: 8px 16px; border-radius: 4px; font-weight: bold; cursor: pointer;">
                            Chiudi
                        </button>
                        <a v-if="currentFeatureId" :href="getResourceLink()" target="_blank"
                            style="background: #0ea5e9; color: white; padding: 8px 16px; border-radius: 4px; font-weight: bold; text-decoration: none; cursor: pointer;">
                            Vai alla risorsa
                        </a>
                    </div>
                </div>
            </div>
            <!-- Backdrop -->
            <div v-if="showPopup && !popupComponent" class="fixed inset-0 z-[55] bg-gray-500/75 dark:bg-gray-900/75"
                @click="closePopup">
            </div>
        </Teleport>
    </div>
</template>

<script>
import { ref, computed, nextTick, onMounted, onUnmounted, watch } from 'vue';
import SlopeChart from './SlopeChart.vue';
import { findExplicitSlopeChartFeature, getSlopeChartTrackFromGeojson, toLineStringFeatureObject } from '../slope-chart/utils.mjs';
import { technicalDataRows } from '../technical-data/utils.mjs';
import { expandExtent, featuresForFit } from '../map-fit/utils.mjs';
import { lineLabelFeatures, lineStyles } from '../line-style/utils.mjs';
import { stackedTooltipText } from '../tooltip/utils.mjs';
import { missingIconNames, pointIconDataUri, pointZIndex } from '../point-icons/utils.mjs';

// OpenLayers imports
import Map from 'ol/Map';
import View from 'ol/View';
import TileLayer from 'ol/layer/Tile';
import VectorLayer from 'ol/layer/Vector';
import VectorSource from 'ol/source/Vector';
import OSM from 'ol/source/OSM';
import GeoJSON from 'ol/format/GeoJSON';
import Overlay from 'ol/Overlay';
import Feature from 'ol/Feature';
import Point from 'ol/geom/Point';
import { Style, Fill, Icon, Stroke, Text, Circle as CircleStyle } from 'ol/style';
import { fromLonLat, toLonLat } from 'ol/proj';
import { defaults as defaultControls } from 'ol/control';
import { defaults as defaultInteractions } from 'ol/interaction';

// html2canvas import
import html2canvas from 'html2canvas';

// Lato in pixel dell'icona di un punto, contorno bianco compreso (oc:9231).
const POINT_ICON_SIZE = 20;

// Disegni delle icone già chiesti al server, per nome: `null` = il set non ce l'ha. Vale per tutte
// le mappe della pagina, così la stessa icona si scarica una volta sola (oc:9231).
const pointIconCache = {};

// Minimo dell'intervallo di aggiornamento delle posizioni live (oc:9040).
const MIN_LIVE_POSITIONS_REFRESH_SECONDS = 10;

export default {
    name: 'FeatureCollectionMap',
    components: {
        SlopeChart,
    },

    props: {
        /** Se valorizzato, ha priorità su geojsonUrl (es. upload in form). */
        inlineGeojson: {
            type: Object,
            default: null
        },
        geojsonUrl: {
            type: String,
            default: ''
        },
        height: {
            type: Number,
            default: 500
        },
        /** Voci della legenda: [{ label, color, dash }]. Vuota = nessuna legenda. */
        legend: {
            type: Array,
            default: () => []
        },
        /** Dati tecnici sotto la mappa: [{ label, value }], già formattati. Vuota = nessun blocco. */
        technicalData: {
            type: Array,
            default: () => []
        },
        showZoomControls: {
            type: Boolean,
            default: true
        },
        mouseWheelZoom: {
            type: Boolean,
            default: true
        },
        dragPan: {
            type: Boolean,
            default: true
        },
        padding: {
            type: Number,
            default: 50
        },
        /** Margine attorno all'inquadratura iniziale, in frazione dell'extent per lato (0.3 = 30%). 0 = come prima (oc:8747). */
        extentMargin: {
            type: Number,
            default: 0
        },
        /** Dopo l'inquadratura iniziale impedisce di allontanarsi oltre quella vista; lo zoom in resta libero (oc:8747). */
        lockZoomOut: {
            type: Boolean,
            default: false
        },
        /** Tooltip con tutte le linee sotto il mouse, una per riga, non solo la prima (oc:8776). */
        stackedTooltip: {
            type: Boolean,
            default: false
        },
        resourceName: {
            type: String,
            default: null
        },
        popupComponent: {
            type: String,
            default: null
        },
        enableScreenshot: {
            type: Boolean,
            default: false
        },
        resourceId: {
            type: [String, Number],
            default: null
        },
        /** Callback opzionale per stili aggiuntivi sui punti: (feature, resolution) => Style | Style[] | null. Riusabile per custom (es. icona X su pali esclusi da export). */
        getAdditionalPointStyles: {
            type: Function,
            default: null
        },
        defaultCursor: {
            type: String,
            default: ''
        },
        /** Ogni clic è una posizione, anche sopra una linea o un punto: niente link, popup né tooltip (oc:9231). */
        placementMode: {
            type: Boolean,
            default: false
        },
        enableSlopeChart: {
            type: Boolean,
            default: true
        },
        // Alla ricarica dei dati mantiene centro e zoom scelti dall'utente:
        // l'inquadratura sul tracciato si fa solo al primo caricamento (oc:8662).
        preserveViewOnReload: {
            type: Boolean,
            default: false
        },
        // Posizioni live da un URL a sé, riscaricate ogni livePositionsRefreshSeconds senza
        // riscaricare il GeoJSON principale e senza cambiare zoom e centro (oc:9040). Senza
        // l'URL il componente si comporta come prima. L'intervallo non scende sotto
        // MIN_LIVE_POSITIONS_REFRESH_SECONDS, perché un valore sbagliato non tempesti il server.
        livePositionsUrl: {
            type: String,
            default: null
        },
        livePositionsRefreshSeconds: {
            type: Number,
            default: 90
        }
    },

    // live-positions-loaded: numero di posizioni ricevute a ogni caricamento riuscito (oc:9040).
    emits: ['feature-click', 'map-ready', 'popup-open', 'popup-close', 'map-click', 'slope-hover', 'live-positions-loaded'],

    setup(props, { emit }) {
        const keydownRoot = ref(null);
        const mapContainer = ref(null);
        const map = ref(null);
        const vectorSource = ref(null);
        const geojsonData = ref(null);
        const featuresMap = ref({});
        const isLoading = ref(true);

        // Tooltip state
        const tooltipElement = ref(null);
        const tooltipOverlay = ref(null);
        const tooltipVisible = ref(false);
        const tooltipText = ref('');

        // Popup state
        const showPopup = ref(false);
        const popupTitle = ref('');
        const popupData = ref({});
        const currentFeatureId = ref(null);
        const currentFeatureProperties = ref({});

        const technicalDataItems = computed(() => technicalDataRows(props.technicalData));

        // Slope chart state
        const slopeChartRef = ref(null);
        const selectedTrackForChart = ref(null);
        const slopeHover = ref({ location: undefined, track: undefined });
        const hoverSource = ref(null); // 'map' | 'chart' | null
        const slopeChartAllowed = ref(false);
        // True quando il GeoJSON indica esplicitamente la linea del profilo:
        // allora ne' il passaggio del mouse ne' il clic su altre linee la
        // sostituiscono (oc:8662).
        const slopeChartLocked = ref(false);
        let hasFitted = false;

        const hoverMarkerSource = ref(null);

        // Layer delle etichette lungo le linee (oc:8747): escluso dalla ricerca delle feature
        // sotto il mouse, così tooltip, clic e profilo vedono solo le linee vere.
        const labelSource = ref(null);
        let labelLayer = null;
        const isHitLayer = (layer) => layer !== labelLayer;

        // Posizioni live (oc:9040): layer e intervallo propri, creati solo con livePositionsUrl.
        const livePositionsSource = ref(null);
        let livePositionsTimer = null;
        let livePositionsWarned = false;

        const loadLivePositions = async () => {
            if (!props.livePositionsUrl || !livePositionsSource.value) {
                return;
            }
            try {
                const response = await fetch(props.livePositionsUrl, { headers: { Accept: 'application/json' } });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const data = await response.json();
                if (!livePositionsSource.value) {
                    return; // smontato durante la richiesta
                }
                const features = new GeoJSON().readFeatures(data, { featureProjection: 'EPSG:3857' });
                livePositionsSource.value.clear();
                livePositionsSource.value.addFeatures(features);
                livePositionsWarned = false;
                emit('live-positions-loaded', features.length);
            } catch (error) {
                // Si tengono i punti precedenti; un solo avviso finché non torna una risposta buona.
                if (!livePositionsWarned) {
                    console.warn('Live positions fetch failed, keeping the previous ones:', error);
                    livePositionsWarned = true;
                }
            }
        };

        const stopLivePositions = () => {
            if (livePositionsTimer !== null) {
                clearInterval(livePositionsTimer);
                livePositionsTimer = null;
            }
        };
        const hoverMarkerFeature = ref(null);

        const setDefaultTrackForChartFromGeojson = (data) => {
            const track = getSlopeChartTrackFromGeojson(data, props.enableSlopeChart);
            slopeChartLocked.value = props.enableSlopeChart && !!findExplicitSlopeChartFeature(data);
            slopeChartAllowed.value = !!track;
            selectedTrackForChart.value = track;
            try {
                const coords = selectedTrackForChart.value?.geometry?.coordinates || [];
                const first = coords?.[0];
                const last = coords?.[coords.length - 1];
                const lens = Array.isArray(coords)
                    ? coords.slice(0, 50).map((c) => (Array.isArray(c) ? c.length : null))
                    : [];
                console.debug('[FeatureCollectionMap] chart coords debug', {
                    points: Array.isArray(coords) ? coords.length : null,
                    first,
                    last,
                    coordLengthsSample: lens,
                });
            } catch (_) {
                /* ignore */
            }
        };

        // Screenshot state
        const isCapturing = ref(false);
        const screenshotCaptured = ref(false); // Flag per evitare screenshot multipli

        // Get link to Nova resource
        const getResourceLink = () => {
            if (!currentFeatureId.value) return '#';
            return `/resources/${props.resourceName}/${currentFeatureId.value}`;
        };

        // L'icona del punto, o null se il punto non ne ha una o il disegno non c'è (ancora).
        const pointIconImage = (featureProps) => {
            const src = pointIconDataUri(
                pointIconCache[featureProps.pointIcon],
                featureProps.pointIconColor,
                featureProps.pointStrokeColor
            );

            return src ? new Icon({ src, width: POINT_ICON_SIZE, height: POINT_ICON_SIZE }) : null;
        };

        // Scarica i disegni che mancano e ridisegna. Senza risposta i punti restano cerchi, e la
        // richiesta si ripete al caricamento successivo.
        const loadPointIcons = async (features) => {
            const names = missingIconNames(features, pointIconCache);
            if (names.length === 0) {
                return;
            }
            try {
                const query = new URLSearchParams({ names: names.join(',') });
                const response = await fetch(`/nova-vendor/feature-collection-map/point-icons?${query}`, {
                    headers: { Accept: 'application/json' }
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const icons = await response.json();
                names.forEach((name) => {
                    pointIconCache[name] = icons[name] ?? null;
                });
                vectorSource.value?.changed();
            } catch (error) {
                console.warn('Point icons not loaded, points stay circles:', error);
            }
        };

        // Style function for features (resolution = metri per pixel, usata anche per callback getAdditionalPointStyles)
        const getFeatureStyle = (feature, resolution) => {
            const featureProps = feature.getProperties();
            const geometryType = feature.getGeometry().getType();

            if (geometryType === 'Point' || geometryType === 'MultiPoint') {
                const baseRadius = featureProps.pointRadius || 6;
                const fillColor = featureProps.pointFillColor || 'rgba(255, 0, 0, 0.8)';
                const strokeColor = featureProps.pointStrokeColor || 'rgba(255, 255, 255, 1)';
                const strokeWidth = featureProps.pointStrokeWidth || 2;

                // Controlla se ci sono più colori checkpoint (bordo multicolore)
                const checkpointRouteColors = featureProps.checkpointRouteColors;

                if (checkpointRouteColors && Array.isArray(checkpointRouteColors) && checkpointRouteColors.length > 1) {
                    // Crea un array di Style per cerchi concentrici multicolore
                    const styles = [];

                    // 1. Cerchio principale con fill
                    // Nel caso normale, lo stroke si estende sia dentro che fuori dal raggio
                    // Il raggio visibile del fill è quindi baseRadius - strokeWidth/2
                    // Per mantenere la stessa dimensione visibile, riduciamo il raggio qui
                    const mainRadius = baseRadius - (strokeWidth / 2);

                    styles.push(new Style({
                        image: new CircleStyle({
                            radius: Math.max(mainRadius, 2), // Minimo 2px per evitare cerchi troppo piccoli
                            fill: new Fill({
                                color: fillColor
                            }),
                            // Nessun stroke sul cerchio principale
                        })
                    }));

                    // 2. Cerchi concentrici per ogni colore checkpoint
                    // Ogni cerchio ha un raggio leggermente più grande del precedente
                    // e uno spessore di 2-3 pixel
                    const colors = checkpointRouteColors;
                    const segmentWidth = 2.5; // Spessore di ogni segmento colorato

                    colors.forEach((color, index) => {
                        // Il primo cerchio concentrico deve iniziare esattamente dal bordo del cerchio principale
                        // Ogni stroke si estende sia dentro che fuori dal raggio di segmentWidth/2
                        // Quindi il raggio del cerchio per lo stroke è: mainRadius + (index * segmentWidth) + (segmentWidth / 2)
                        const radius = mainRadius + (index * segmentWidth) + (segmentWidth / 2);

                        styles.push(new Style({
                            image: new CircleStyle({
                                radius: radius,
                                fill: new Fill({
                                    color: 'transparent' // Trasparente, solo il bordo è visibile
                                }),
                                stroke: new Stroke({
                                    color: color,
                                    width: segmentWidth
                                })
                            })
                        }));
                    });

                    // Stili aggiuntivi opzionali (es. icona X per pali esclusi da export in SignageMap)
                    if (props.getAdditionalPointStyles) {
                        const extra = props.getAdditionalPointStyles(feature, resolution);
                        if (extra) {
                            const arr = Array.isArray(extra) ? extra : [extra];
                            styles.push(...arr);
                        }
                    }
                    return styles;
                } else {
                    // Stile normale con un solo colore, o l'icona del punto se c'è (oc:9231)
                    const iconImage = pointIconImage(featureProps);
                    let styles = [new Style({
                        image: iconImage || new CircleStyle({
                            radius: baseRadius,
                            fill: new Fill({
                                color: fillColor
                            }),
                            stroke: new Stroke({
                                color: strokeColor,
                                width: strokeWidth
                            })
                        }),
                        zIndex: pointZIndex(featureProps)
                    })];
                    if (props.getAdditionalPointStyles) {
                        const extra = props.getAdditionalPointStyles(feature, resolution);
                        if (extra) {
                            const arr = Array.isArray(extra) ? extra : [extra];
                            styles = styles.concat(arr);
                        }
                    }
                    return styles.length === 1 ? styles[0] : styles;
                }
            }

            // Colori, tratteggio (oc:8719), gruppo di disegno (oc:8747) e stile da lontano
            // (oc:8776): vedi lineStyles. Un solo stile = lo stesso oggetto di sempre.
            // Lo zIndex dello stile ordina il disegno fra feature diverse dello stesso layer:
            // i cammini stanno sotto la traccia. Un elenco vuoto non
            // disegna la feature e la toglie dalla ricerca sotto il mouse.
            // Le etichette lungo le linee stanno su labelLayer, non qui.
            const styles = lineStyles(featureProps, resolution).map((spec) => new Style({
                stroke: new Stroke({
                    color: spec.strokeColor,
                    width: spec.strokeWidth,
                    lineDash: spec.lineDash,
                    lineDashOffset: spec.lineDashOffset,
                    lineCap: spec.lineCap
                }),
                fill: new Fill({
                    color: spec.fillColor
                }),
                zIndex: spec.zIndex
            }));
            return styles.length === 1 ? styles[0] : styles;
        };

        // Etichetta lungo la linea, come i nomi delle strade OSM (oc:8747): testo nel colore della
        // linea con alone bianco, solo dove ci sta (overflow false) e senza pieghe brusche.
        const getLineLabelStyle = (feature) => new Style({
            text: new Text({
                text: feature.get('labelText'),
                placement: 'line',
                overflow: false,
                maxAngle: Math.PI / 4,
                font: 'bold 12px sans-serif',
                fill: new Fill({ color: feature.get('labelColor') }),
                stroke: new Stroke({ color: 'rgba(255, 255, 255, 0.95)', width: 3 })
            })
        });

        const applyGeoJSONData = (data) => {
            if (!vectorSource.value || !map.value) {
                isLoading.value = false;
                return;
            }
            geojsonData.value = data;
            featuresMap.value = {};
            if (data.features) {
                data.features.forEach(feature => {
                    if (feature.properties && feature.properties.id) {
                        featuresMap.value[String(feature.properties.id)] = feature;
                    }
                });
            }
            setDefaultTrackForChartFromGeojson(data);

            const format = new GeoJSON();
            const features = format.readFeatures(data, {
                featureProjection: 'EPSG:3857'
            });

            vectorSource.value.clear();
            vectorSource.value.addFeatures(features);
            loadPointIcons(data.features);

            // Etichette su feature separate, fuori da fit, tooltip, popup e profilo (oc:8747).
            if (labelSource.value) {
                labelSource.value.clear();
                labelSource.value.addFeatures(format.readFeatures(
                    { type: 'FeatureCollection', features: lineLabelFeatures(data) },
                    { featureProjection: 'EPSG:3857' }
                ));
            }

            const reloaded = hasFitted;

            if (features.length > 0 && !(props.preserveViewOnReload && reloaded)) {
                // Le feature `context: true` sono sfondo e non entrano nel fit; fra le altre si
                // preferiscono le linee. extentMargin allarga la vista attorno al risultato (oc:8747).
                const tempSource = new VectorSource();
                tempSource.addFeatures(featuresForFit(features));
                const extent = expandExtent(tempSource.getExtent(), props.extentMargin);

                const view = map.value.getView();

                const size = map.value.getSize();
                if (size && extent && extent[0] !== Infinity) {
                    const center = [
                        (extent[0] + extent[2]) / 2,
                        (extent[1] + extent[3]) / 2
                    ];

                    const width = extent[2] - extent[0];
                    const height = extent[3] - extent[1];
                    const aspectRatio = width / height;
                    const mapAspectRatio = size[0] / size[1];

                    let resolution;
                    if (aspectRatio > mapAspectRatio) {
                        resolution = width / (size[0] - props.padding * 2);
                    } else {
                        resolution = height / (size[1] - props.padding * 2);
                    }

                    const maxResolution = view.getMaxResolution();
                    const zoom = Math.log2(maxResolution / resolution);
                    const maxZoom = Math.min(view.getMaxZoom() || 17, 17);

                    const fittedZoom = Math.min(Math.max(zoom, 0), maxZoom);
                    view.setCenter(center);
                    view.setZoom(fittedZoom);
                    if (props.lockZoomOut) {
                        // Non ci si allontana oltre l'inquadratura iniziale (oc:8747).
                        view.setMinZoom(fittedZoom);
                    }
                }
            }

            if (features.length > 0) {
                hasFitted = true;
            }

            if (props.enableScreenshot && !screenshotCaptured.value) {
                map.value.once('rendercomplete', () => {
                    captureScreenshot();
                });
            }

            emit('map-ready', { map: map.value, features, geojson: data, featuresMap: featuresMap.value, reloaded });
            isLoading.value = false;
        };

        const loadGeoJSON = async () => {
            console.log('Loading GeoJSON from:', props.geojsonUrl, 'inline:', !!props.inlineGeojson);
            isLoading.value = true;
            try {
                if (props.inlineGeojson) {
                    applyGeoJSONData(props.inlineGeojson);
                    return;
                }
                if (!props.geojsonUrl) {
                    isLoading.value = false;
                    return;
                }

                const response = await fetch(props.geojsonUrl);

                if (!response.ok) {
                    console.error('GeoJSON fetch failed:', response.status, response.statusText);
                    isLoading.value = false;
                    return;
                }

                const data = await response.json();
                applyGeoJSONData(data);
            } catch (error) {
                console.error('Error loading GeoJSON:', error);
                isLoading.value = false;
            }
        };

        // Handle feature click - can be overridden in child components
        const handleFeatureClick = (feature, featureProps) => {
            const clickAction = featureProps.clickAction || (featureProps.link ? 'link' : 'none');
            try {
                if (slopeChartLocked.value) {
                    // La linea del profilo la decide il GeoJSON: il clic su un'altra
                    // linea apre il suo link ma non cambia il profilo (oc:8662).
                } else if (!props.enableSlopeChart || !slopeChartAllowed.value) {
                    // Non mostrare il chart se disabilitato o se ci sono più linee nella FeatureCollection
                    selectedTrackForChart.value = null;
                } else {
                    const geom = feature?.getGeometry?.();
                    const type = geom?.getType?.();
                    if (type === 'LineString' || type === 'MultiLineString') {
                        const format = new GeoJSON();
                        const obj = format.writeFeatureObject(feature, {
                            featureProjection: 'EPSG:3857',
                            dataProjection: 'EPSG:4326',
                        });
                        selectedTrackForChart.value = toLineStringFeatureObject(obj);
                    }
                }
            } catch (e) {
                console.warn('Impossibile impostare traccia per slope chart', e);
            }

            switch (clickAction) {
                case 'popup':
                    openPopup(feature, featureProps);
                    break;

                case 'link':
                    if (featureProps.link) {
                        window.open(featureProps.link, '_blank');
                    }
                    emit('feature-click', { feature, properties: featureProps, action: 'link' });
                    break;

                default:
                    emit('feature-click', { feature, properties: featureProps, action: 'none' });
            }
        };

        // Open popup - can be overridden in child components
        const openPopup = (feature, featureProps) => {
            currentFeatureId.value = featureProps.id;
            currentFeatureProperties.value = featureProps;
            popupTitle.value = featureProps.name || featureProps.tooltip || `#${featureProps.id}`;
            popupData.value = featureProps.dem || {};

            showPopup.value = true;

            emit('popup-open', {
                feature,
                properties: featureProps,
                id: featureProps.id,
                dem: featureProps.dem,
                featuresMap: featuresMap.value
            });

            emit('feature-click', { feature, properties: featureProps, action: 'popup' });

            nextTick(() => keydownRoot.value?.focus());
        };

        // Handle map click
        const handleClick = (event) => {
            if (props.placementMode) {
                const [lon, lat] = toLonLat(event.coordinate);
                emit('map-click', { lon, lat });
                return;
            }
            const pixel = event.pixel;
            const features = map.value.getFeaturesAtPixel(pixel, { layerFilter: isHitLayer });

            if (features && features.length > 0) {
                const feature = features[0];
                const featureProps = feature.getProperties();
                handleFeatureClick(feature, featureProps);
            } else {
                const [lon, lat] = toLonLat(event.coordinate);
                emit('map-click', { lon, lat });
            }
        };

        // Handle pointer move for cursor change and tooltip
        const handlePointerMove = (event) => {
            if (props.placementMode) {
                map.value.getTargetElement().style.cursor = 'crosshair';
                tooltipVisible.value = false;
                return;
            }
            const pixel = event.pixel;
            const feature = map.value.forEachFeatureAtPixel(
                pixel,
                (f) => f,
                { hitTolerance: 6, layerFilter: isHitLayer }
            );

            if (feature) {
                const featureProps = feature.getProperties();

                // Mostra il cursore pointer solo se c'è un link o un'azione di click
                if (featureProps.link || featureProps.clickAction === 'popup') {
                    map.value.getTargetElement().style.cursor = 'pointer';
                } else {
                    map.value.getTargetElement().style.cursor = 'default';
                }

                // Mostra sempre il tooltip se presente, indipendentemente dal link.
                // Con stackedTooltip (oc:8776) il testo raccoglie tutte le linee sotto il mouse;
                // cursore, link e profilo restano legati alla prima, come sempre.
                const tooltip = props.stackedTooltip
                    ? stackedTooltipText(map.value.getFeaturesAtPixel(pixel, { hitTolerance: 6, layerFilter: isHitLayer })
                        .map((f) => f.getProperties()))
                    : (featureProps.tooltip || featureProps.name);

                if (tooltip && tooltipOverlay.value) {
                    tooltipText.value = tooltip;
                    tooltipVisible.value = true;
                    tooltipOverlay.value.setPosition(event.coordinate);
                } else {
                    tooltipVisible.value = false;
                }

                // Sync hover mappa -> slope chart quando si passa su una linea
                try {
                    if (!props.enableSlopeChart) {
                        return;
                    }
                    const geom = feature?.getGeometry?.();
                    const type = geom?.getType?.();
                    // Con la linea del profilo fissata conta solo se il mouse e' su
                    // quella linea, anche quando sopra c'e' altro — un vicino o una
                    // traccia con la stessa geometria, un'etichetta: la si cerca
                    // apposta, invece di guardare solo la feature piu' in alto (oc:8662).
                    const onChartLine = slopeChartLocked.value
                        ? !!map.value.forEachFeatureAtPixel(
                            pixel,
                            (f) => (f.get('slopeChart') === true ? f : undefined),
                            { hitTolerance: 6, layerFilter: isHitLayer },
                        )
                        : (type === 'LineString' || type === 'MultiLineString');
                    if (onChartLine) {
                        const [lon, lat] = toLonLat(event.coordinate);
                        hoverSource.value = 'map';
                        slopeChartRef.value?.setHoverLocation?.({ lon, lat });
                    } else if (hoverSource.value === 'map') {
                        slopeChartRef.value?.clearHover?.();
                        hoverSource.value = null;
                    }
                } catch (_) {
                    /* ignore */
                }
            } else {
                map.value.getTargetElement().style.cursor = props.defaultCursor || '';
                tooltipVisible.value = false;
                if (hoverSource.value === 'map') {
                    slopeChartRef.value?.clearHover?.();
                    hoverSource.value = null;
                }
            }
        };

        // Close popup
        const closePopup = () => {
            showPopup.value = false;
            emit('popup-close', { id: currentFeatureId.value });
            currentFeatureId.value = null;
            currentFeatureProperties.value = {};
            popupData.value = {};
        };

        const onSlopeHover = (payload) => {
            if (!props.enableSlopeChart) {
                return;
            }
            slopeHover.value = payload || { location: undefined, track: undefined };
            emit('slope-hover', slopeHover.value);
            // TODO: in seguito qui agganceremo evidenziazione tratto su mappa usando slopeHover.track

            // Sync slope chart -> marker su mappa
            if (!map.value) {
                return;
            }
            hoverSource.value = 'chart';
            const loc = slopeHover.value?.location;
            const lon = Number(loc?.lon);
            const lat = Number(loc?.lat);
            if (!Number.isFinite(lon) || !Number.isFinite(lat)) {
                if (hoverMarkerFeature.value) {
                    hoverMarkerSource.value?.removeFeature(hoverMarkerFeature.value);
                    hoverMarkerFeature.value = null;
                }
                return;
            }
            const coord3857 = fromLonLat([lon, lat]);
            if (!hoverMarkerFeature.value) {
                hoverMarkerFeature.value = new Feature(new Point(coord3857));
                hoverMarkerSource.value?.addFeature(hoverMarkerFeature.value);
            } else {
                hoverMarkerFeature.value.getGeometry().setCoordinates(coord3857);
            }
        };

        // Capture screenshot of the map
        const captureScreenshot = async () => {
            if (!map.value || !mapContainer.value || isCapturing.value || screenshotCaptured.value) {
                return;
            }

            // Verifica che resourceName e resourceId siano disponibili
            if (!props.resourceName || !props.resourceId) {
                console.warn('Impossibile salvare lo screenshot: informazioni risorsa non disponibili.');
                return;
            }

            isCapturing.value = true;
            screenshotCaptured.value = true; // Evita screenshot multipli

            try {
                // Nascondi temporaneamente il tooltip se visibile
                const tooltipWasVisible = tooltipVisible.value;
                tooltipVisible.value = false;

                // Cattura lo screenshot del container della mappa
                const canvas = await html2canvas(mapContainer.value, {
                    useCORS: true,
                    logging: false,
                    backgroundColor: '#ffffff',
                    scale: 1,
                    width: mapContainer.value.offsetWidth,
                    height: mapContainer.value.offsetHeight
                });

                // Ripristina il tooltip se era visibile
                tooltipVisible.value = tooltipWasVisible;

                // Converti il canvas in base64
                const imageData = canvas.toDataURL('image/png');

                // Invia l'immagine al backend
                const response = await fetch(`/nova-vendor/feature-collection-map/screenshot/${props.resourceName}/${props.resourceId}`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                    },
                    body: JSON.stringify({
                        image: imageData
                    })
                });

                if (!response.ok) {
                    const errorData = await response.json().catch(() => ({ message: 'Errore sconosciuto' }));
                    throw new Error(errorData.message || `Errore HTTP: ${response.status}`);
                }

                const result = await response.json();

                // Mostra messaggio di successo solo se non è automatico (per non disturbare l'utente)
                // Nova.success('Screenshot salvato con successo!');
                console.log('Screenshot salvato automaticamente:', result);

            } catch (error) {
                console.error('Errore durante la cattura dello screenshot:', error);
                // Non mostrare errori all'utente se è automatico, solo in console
                // Nova.error('Errore durante il salvataggio dello screenshot: ' + (error.message || 'Errore sconosciuto'));
                screenshotCaptured.value = false; // Permetti di riprovare in caso di errore
            } finally {
                isCapturing.value = false;
            }
        };

        // Initialize map
        onMounted(() => {
            vectorSource.value = new VectorSource();

            const vectorLayer = new VectorLayer({
                source: vectorSource.value,
                style: getFeatureStyle,
                zIndex: 10
            });

            // Etichette delle linee (oc:8747): layer proprio sopra tutto, con declutter solo qui.
            labelSource.value = new VectorSource();
            labelLayer = new VectorLayer({
                source: labelSource.value,
                style: getLineLabelStyle,
                declutter: true,
                zIndex: 20
            });

            hoverMarkerSource.value = new VectorSource();
            const hoverMarkerLayer = new VectorLayer({
                source: hoverMarkerSource.value,
                // Colori come array e non come stringa: OpenLayers li usa cosi'
                // come sono. Una stringa passa da `color-parse` per il canvas di
                // hit detection del cerchio, e nel bundle del catasto quel
                // parsing fallisce: l'eccezione interrompe il disegno e la mappa
                // si svuota al primo passaggio sul profilo (oc:8662).
                style: new Style({
                    image: new CircleStyle({
                        radius: 6,
                        fill: new Fill({ color: [0, 0, 0, 0.9] }),
                        stroke: new Stroke({ color: [255, 255, 255, 1], width: 2 })
                    })
                }),
                zIndex: 5
            });

            map.value = new Map({
                target: mapContainer.value,
                layers: [
                    new TileLayer({
                        source: new OSM()
                    }),
                    hoverMarkerLayer,
                    vectorLayer,
                    labelLayer
                ],
                view: new View({
                    center: fromLonLat([12.5, 42.5]),
                    zoom: 6
                }),
                controls: defaultControls({
                    zoom: props.showZoomControls
                }),
                interactions: defaultInteractions({
                    mouseWheelZoom: props.mouseWheelZoom,
                    dragPan: props.dragPan,
                    keyboard: false
                })
            });

            // Create tooltip overlay
            tooltipOverlay.value = new Overlay({
                element: tooltipElement.value,
                positioning: 'bottom-center',
                offset: [0, -10],
                stopEvent: false
            });
            map.value.addOverlay(tooltipOverlay.value);

            map.value.on('click', handleClick);
            map.value.on('pointermove', handlePointerMove);

            loadGeoJSON();

            if (props.livePositionsUrl) {
                livePositionsSource.value = new VectorSource();
                map.value.addLayer(new VectorLayer({
                    source: livePositionsSource.value,
                    style: getFeatureStyle,
                    zIndex: 15
                }));
                loadLivePositions();
                livePositionsTimer = setInterval(
                    loadLivePositions,
                    Math.max(MIN_LIVE_POSITIONS_REFRESH_SECONDS, props.livePositionsRefreshSeconds) * 1000
                );
            }
        });

        // Cleanup
        onUnmounted(() => {
            stopLivePositions();
            livePositionsSource.value = null;
            if (map.value) {
                // Importante: setTarget(null) NON rimuove i listener globali dei drag interaction.
                // dispose() esegue il teardown completo (pointermove/pointerup su document inclusi).
                map.value.un('click', handleClick);
                map.value.un('pointermove', handlePointerMove);
                map.value.setTarget(null);
                map.value.dispose();
                map.value = null;
            }
            tooltipOverlay.value = null;
            tooltipVisible.value = false;
        });

        watch(() => props.geojsonUrl, (newUrl, oldUrl) => {
            if (newUrl && newUrl !== oldUrl && !props.inlineGeojson) {
                console.log('GeoJSON URL changed, reloading map:', { oldUrl, newUrl });
                screenshotCaptured.value = false;
                loadGeoJSON();
            }
        }, { immediate: false });

        watch(() => props.inlineGeojson, () => {
            screenshotCaptured.value = false;
            loadGeoJSON();
        }, { deep: true });

        return {
            // Props (for template)
            popupComponent: props.popupComponent,
            technicalDataItems,
            enableScreenshot: props.enableScreenshot,
            // Refs
            keydownRoot,
            mapContainer,
            tooltipElement,
            tooltipVisible,
            tooltipText,
            // Loading state
            isLoading,
            // Popup state
            showPopup,
            popupTitle,
            popupData,
            currentFeatureId,
            currentFeatureProperties,
            slopeChartRef,
            selectedTrackForChart,
            slopeHover,
            onSlopeHover,
            // Screenshot state
            isCapturing,
            screenshotCaptured,
            // Methods
            closePopup,
            getResourceLink,
            captureScreenshot,
            // Exposed for child components
            map,
            vectorSource,
            featuresMap,
            openPopup,
            loadGeoJSON
        };
    }
};
</script>

<style scoped>
.feature-collection-map-container {
    position: relative;
    width: 100%;
}

.slope-chart-container {
    margin-top: 10px;
}

.map-wrapper {
    position: relative;
}

/* Fuori dai comandi la mappa si trascina e si clicca come sempre. */
.map-controls {
    position: absolute;
    top: 8px;
    right: 8px;
    z-index: 5;
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: flex-end;
    max-width: calc(100% - 56px);
    pointer-events: none;
}

.map-controls :slotted(button) {
    pointer-events: auto;
}

/* Il riquadro non intercetta il drag fuori da sé: il wrapper non ha pointer-events propri. */
.map-legend {
    position: absolute;
    left: 8px;
    bottom: 8px;
    z-index: 5;
    max-width: 60%;
    padding: 6px 8px;
    border-radius: 4px;
    background: rgba(255, 255, 255, 0.9);
    color: #1f2937;
    font-size: 12px;
    line-height: 1.3;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
}

.map-legend-item {
    display: flex;
    align-items: center;
    gap: 8px;
}

.map-legend-item + .map-legend-item {
    margin-top: 4px;
}

.map-legend-sample {
    flex: 0 0 28px;
    width: 28px;
    height: 0;
    border-top-width: 4px;
}

:global(.dark) .map-legend {
    background: rgba(31, 41, 55, 0.9);
    color: #f3f4f6;
}

/* Dati tecnici: griglia di righe etichetta/valore, stessi colori della legenda. */
.map-technical-data {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 6px 16px;
    margin: 10px 0 0;
    padding: 8px 12px;
    border-radius: 4px;
    background: #f9fafb;
    color: #1f2937;
    font-size: 13px;
    line-height: 1.3;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15);
}

.map-technical-data-row {
    display: flex;
    justify-content: space-between;
    gap: 8px;
}

.map-technical-data-label {
    color: #6b7280;
}

.map-technical-data-value {
    margin: 0;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}

:global(.dark) .map-technical-data {
    background: rgba(31, 41, 55, 0.9);
    color: #f3f4f6;
}

:global(.dark) .map-technical-data-label {
    color: #9ca3af;
}

.map-container {
    width: 100%;
    height: v-bind('height + "px"');
    border-radius: 4px;
    overflow: hidden;
}

.map-tooltip {
    position: absolute;
    background-color: rgba(0, 0, 0, 0.8);
    color: white;
    padding: 4px 8px;
    border-radius: 4px;
    font-size: 12px;
    /* pre: come nowrap, ma va a capo sui \n del tooltip con tutte le linee (oc:8776). */
    white-space: pre;
    pointer-events: none;
    z-index: 100;
}

.screenshot-button {
    position: absolute;
    top: 10px;
    right: 10px;
    z-index: 1000;
    background-color: #0ea5e9;
    color: white;
    border: none;
    padding: 8px 16px;
    border-radius: 4px;
    font-size: 14px;
    font-weight: 500;
    cursor: pointer;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.2);
    transition: background-color 0.2s, opacity 0.2s;
}

.screenshot-button:hover:not(:disabled) {
    background-color: #0284c7;
}

.screenshot-button:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}

.loading-overlay {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background-color: rgba(255, 255, 255, 0.9);
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    z-index: 1000;
    border-radius: 4px;
}

.loading-spinner {
    width: 40px;
    height: 40px;
    border: 4px solid #f3f4f6;
    border-top: 4px solid #0ea5e9;
    border-radius: 50%;
    animation: spin 1s linear infinite;
}

.loading-text {
    margin-top: 12px;
    color: #6b7280;
    font-size: 14px;
    font-weight: 500;
}

@keyframes spin {
    0% {
        transform: rotate(0deg);
    }

    100% {
        transform: rotate(360deg);
    }
}

.map-loading {
    opacity: 0.5;
    pointer-events: none;
}
</style>
