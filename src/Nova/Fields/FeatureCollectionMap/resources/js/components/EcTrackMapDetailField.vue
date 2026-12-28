<template>
    <!-- La mappa della traccia (oc:9231): quella comune, più il pulsante «Aggiungi EC POI» al suo interno. -->
    <DetailField v-bind="$props" :placement-mode="placingPoint" @map-click="handleMapClick">
        <template v-if="field.addPointAction" #map-controls>
            <span role="status" class="add-point-hint" :class="{ 'add-point-hint-empty': !placingPoint }">
                {{ placingPoint ? field.addPointAction.hint : '' }}
            </span>
            <button type="button" :aria-pressed="placingPoint ? 'true' : 'false'" data-test="map-add-point"
                class="add-point-button" @click="togglePlacing">
                <!-- Segnaposto con il più; mentre si sceglie il punto, una X. -->
                <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path v-if="placingPoint" d="M6 6l12 12M18 6L6 18" />
                    <path v-else d="M12 21.5s7-6.2 7-11.5a7 7 0 1 0-14 0c0 5.3 7 11.5 7 11.5zM12 7v6M9 10h6" />
                </svg>
                {{ placingPoint ? field.addPointAction.cancelLabel : field.addPointAction.label }}
            </button>
        </template>
    </DetailField>
</template>

<script>
import DetailField from './DetailField.vue';
import { buildCreateUrl } from '../poi-placement/utils.mjs';

export default {
    name: 'DetailEcTrackMap',

    components: {
        DetailField
    },

    props: ['index', 'resource', 'resourceName', 'resourceId', 'field'],

    data() {
        return {
            placingPoint: false,
            leaving: false
        };
    },

    beforeUnmount() {
        this.stopPlacing();
    },

    methods: {
        togglePlacing() {
            if (this.placingPoint) {
                this.stopPlacing();
                return;
            }
            this.placingPoint = true;
            window.addEventListener('keydown', this.cancelPlacingOnEsc);
        },
        stopPlacing() {
            this.placingPoint = false;
            this.leaving = false;
            window.removeEventListener('keydown', this.cancelPlacingOnEsc);
        },
        cancelPlacingOnEsc(event) {
            if (event.key === 'Escape') {
                this.stopPlacing();
            }
        },
        handleMapClick(point) {
            // `leaving`: il secondo clic di un doppio clic non apre il form due volte. La modalità resta
            // accesa fino al cambio di pagina, così la mappa non si ricarica nel frattempo.
            if (!this.placingPoint || this.leaving) {
                return;
            }
            this.leaving = true;
            Nova.visit(buildCreateUrl(this.field.addPointAction.url, point));
        }
    }
};
</script>

<style scoped>
/* Stessi colori dei comandi dello zoom, che restano chiari anche con il tema scuro: sotto c'è la mappa. */
.add-point-button {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    gap: 6px;
    height: 32px;
    padding: 0 10px;
    border: 0;
    border-radius: 4px;
    background: #fff;
    color: #374151;
    font-size: 13px;
    font-weight: 600;
    line-height: 1;
    cursor: pointer;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
    transition: background-color 0.15s;
}

.add-point-button:hover {
    background: #f3f4f6;
}

.add-point-button:focus-visible {
    outline: 2px solid rgb(var(--colors-primary-500));
    outline-offset: 2px;
}

.add-point-hint {
    padding: 6px 8px;
    border-radius: 4px;
    background: rgba(255, 255, 255, 0.95);
    color: #1f2937;
    font-size: 13px;
    line-height: 1.3;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
}

/* Resta nella pagina anche vuota: chi usa uno screen reader sente il testo solo se il contenitore c'era già. */
.add-point-hint-empty {
    padding: 0;
    box-shadow: none;
}
</style>
