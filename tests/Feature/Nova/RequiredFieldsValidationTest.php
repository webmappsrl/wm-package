<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Services\RolesAndPermissionsService;

/**
 * I campi che Nova mostra come obbligatori devono essere validati dal server (oc:9181).
 *
 * `->required()` di Nova disegna solo l'asterisco: senza una regola `required` il campo vuoto
 * arriva al database, che lo rifiuta con un 500 («Not null violation»), oppure il record si salva
 * vuoto. L'utente vede un errore generico invece di «Il campo … è obbligatorio.».
 *
 * La geometria è obbligatoria solo in creazione: in update il campo mappa non la invia se non la
 * si tocca (`FeatureCollectionMap/resources/js/components/FormField.vue`, `fill()`), e una regola
 * valida anche in update bloccherebbe ogni salvataggio.
 *
 * Usa `Tests\TestCase` dello shard perché fa richieste HTTP a Nova: si lancia dal consumer ed è
 * negli `<exclude>` di `phpunit.xml.dist`.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    config([
        'filesystems.disks.s3.region' => 'eu-west-1',
        'filesystems.disks.wmfe.region' => 'eu-west-1',
        'cache.stores.redis.driver' => 'array',
        'database.redis.client' => 'predis',
    ]);
    Storage::fake('wmfe');
    Storage::fake('s3');
    // Un'App creata in Nova potrebbe scrivere sul registro condiviso (oc:8251).
    Storage::fake('well_known_registry');
    Bus::fake();
    Http::fake();

    RolesAndPermissionsService::seedDatabase();
    $this->user = User::factory()->create();
    $this->user->assignRole('Administrator');

    $this->testApp = App::factory()->createQuietly([
        'map_bbox' => '[10.39637,43.71683,10.52729,43.84512]',
    ]);
});

it('asks for the geometry when creating an ec track without it', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/ec-tracks', [
            'translations_name_it' => 'Traccia senza geometria',
            'app' => $this->testApp->id,
            'user' => $this->user->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('geometry');
});

it('asks for the geometry when creating an ec poi without it', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/ec-pois', [
            'translations_name_it' => 'POI senza geometria',
            'app' => $this->testApp->id,
            'user' => $this->user->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('geometry');
});

it('keeps saving an ec track updated without touching the geometry', function () {
    $track = EcTrack::factory()->createQuietly([
        'app_id' => $this->testApp->id,
        'user_id' => $this->user->id,
        'osmid' => null,
    ]);

    $this->actingAs($this->user)
        ->putJson("/nova-api/ec-tracks/{$track->id}", [
            'translations_name_it' => 'Nome nuovo',
            'app' => $this->testApp->id,
            'user' => $this->user->id,
        ])
        ->assertOk();
});

it('asks for the name when creating an app without it', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/apps', [
            'name' => '',
            'sku' => 'it.webmapp.test'.uniqid(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
});

it('asks for the name when updating an app without it', function () {
    $this->actingAs($this->user)
        ->putJson("/nova-api/apps/{$this->testApp->id}", [
            'name' => '',
            'sku' => $this->testApp->sku,
            // Gli altri campi obbligatori del form di update, perché l'unico errore sia il nome.
            'start_end_icons_min_zoom' => 10,
            'ref_on_track_min_zoom' => 10,
            'default_language' => 'it',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');
});

it('asks for the mode when creating a feature collection without it', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/feature-collections', [
            'name' => 'Collezione senza modalità',
            'app' => $this->testApp->id,
            'mode' => '',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('mode');
});

it('asks for the name in at least one language when creating a layer without it', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/layers', [
            'translations_name_it' => '',
            'translations_name_en' => '',
            'translations_name_fr' => '',
            'appOwner' => $this->testApp->id,
            'layerOwner' => $this->user->id,
        ])
        ->assertStatus(422)
        // Un solo errore, sulla prima lingua: non uno per ogni lingua vuota.
        ->assertJsonValidationErrors('translations_name_it')
        ->assertJsonMissingValidationErrors(['translations_name_en', 'translations_name_fr']);
});

it('creates a layer named in one language only', function () {
    $this->actingAs($this->user)
        ->postJson('/nova-api/layers', [
            'translations_name_it' => '',
            'translations_name_en' => 'Trails',
            'appOwner' => $this->testApp->id,
            'layerOwner' => $this->user->id,
        ])
        ->assertCreated();
});
