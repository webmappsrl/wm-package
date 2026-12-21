<?php

namespace Wm\WmPackage\Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Models\Assignment;
use Wm\WmPackage\Models\EcTrack;
use Wm\WmPackage\Services\RolesAndPermissionsService;
use Wm\WmPackage\Support\AssignableRegistry;
use Wm\WmPackage\Tests\TestCase;
use Wm\WmPackage\Traits\AssignableModel;

/**
 * Le assegnazioni utente↔ambito (oc:9158).
 */
class AssignmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RolesAndPermissionsService::seedDatabase();

        // Creare una EcTrack accoda la catena del DEM, che parla con un servizio esterno:
        // qui servono solo le policy, non il calcolo dei dati tecnici.
        Bus::fake();
        Http::fake();
    }

    /** R1 — la riga nasce con il tipo della morphMap, non con la classe reale del package. */
    public function test_il_tipo_salvato_e_quello_della_morph_map(): void
    {
        $app = App::factory()->create();
        $user = User::factory()->create();

        $app->assignedUsers()->attach($user->id, ['role' => Assignment::ROLE_EDITOR]);

        $this->assertDatabaseHas('assignables', [
            'user_id' => $user->id,
            'assignable_type' => 'App\Models\App',
            'assignable_id' => $app->id,
            'role' => Assignment::ROLE_EDITOR,
        ]);
    }

    /** R1 — cancellato l'ambito, la riga non resta orfana. */
    public function test_cancellare_l_ambito_porta_via_le_assegnazioni(): void
    {
        $app = App::factory()->create();
        $user = User::factory()->create();
        $app->assignedUsers()->attach($user->id, ['role' => Assignment::ROLE_EDITOR]);

        $app->delete();

        $this->assertDatabaseCount('assignables', 0);
    }

    /** R2 — il punto unico risponde per un modello che il package non conosce. */
    public function test_il_meccanismo_vale_anche_per_un_modello_che_il_package_non_conosce(): void
    {
        AssignableRegistry::register(AssignmentTestScope::class, [Assignment::ROLE_EDITOR]);

        $user = User::factory()->create();
        $scope = new AssignmentTestScope(['id' => 42]);
        $scope->exists = true;

        $this->assertFalse($user->isAssignedTo($scope));

        Assignment::create([
            'user_id' => $user->id,
            'assignable_type' => $scope->getMorphClass(),
            'assignable_id' => 42,
            'role' => Assignment::ROLE_EDITOR,
        ]);

        $this->assertTrue($user->fresh()->isAssignedTo($scope));
    }

    /** R1 — un tipo non dichiarato non entra in tabella. */
    public function test_un_tipo_non_registrato_viene_rifiutato(): void
    {
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        Assignment::create([
            'user_id' => $user->id,
            'assignable_type' => 'App\Models\Sconosciuto',
            'assignable_id' => 1,
            'role' => Assignment::ROLE_EDITOR,
        ]);
    }

    /** R1 — un ruolo non previsto per quel tipo non entra in tabella. */
    public function test_un_ruolo_non_previsto_viene_rifiutato(): void
    {
        $app = App::factory()->create();
        $user = User::factory()->create();

        $this->expectException(InvalidArgumentException::class);

        $app->assignedUsers()->attach($user->id, ['role' => 'owner']);
    }

    /** R3 — l'assegnazione dà view e update, non delete. */
    public function test_l_assegnato_vede_e_modifica_ma_non_cancella(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('Editor');
        $app = App::factory()->create(['user_id' => $owner->id]);
        $track = EcTrack::factory()->create(['app_id' => $app->id, 'user_id' => $owner->id, 'osmid' => null]);

        $assigned = User::factory()->create();
        $assigned->assignRole('Editor');

        $this->assertFalse($assigned->can('view', $track));
        $this->assertFalse($assigned->can('update', $track));

        $app->assignedUsers()->attach($assigned->id, ['role' => Assignment::ROLE_EDITOR]);
        $assigned = $assigned->fresh();

        $this->assertTrue($assigned->can('view', $track));
        $this->assertTrue($assigned->can('update', $track));
        $this->assertFalse($assigned->can('delete', $track));
    }

    /** R3, R5 — l'owner non perde niente, prima e dopo. */
    public function test_l_owner_resta_come_prima(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('Editor');
        $app = App::factory()->create(['user_id' => $owner->id]);
        $track = EcTrack::factory()->create(['app_id' => $app->id, 'user_id' => $owner->id, 'osmid' => null]);

        $this->assertTrue($owner->can('view', $track));
        $this->assertTrue($owner->can('update', $track));
        $this->assertTrue($owner->can('delete', $track));
        $this->assertEquals([$app->id], $owner->editableAppIds()->all());
    }

    /** R4 — le liste sommano le app possedute e quelle assegnate. */
    public function test_le_app_lavorabili_sono_possedute_piu_assegnate(): void
    {
        $user = User::factory()->create();
        $owned = App::factory()->create(['user_id' => $user->id]);
        $assigned = App::factory()->create();

        $this->assertEquals([$owned->id], $user->editableAppIds()->all());

        $assigned->assignedUsers()->attach($user->id, ['role' => Assignment::ROLE_EDITOR]);

        $this->assertEqualsCanonicalizing(
            [$owned->id, $assigned->id],
            $user->fresh()->editableAppIds()->all()
        );
    }

    /** R7, R8 — assegnare richiede il permesso, dai due lati. */
    public function test_assegnare_richiede_il_permesso(): void
    {
        $app = App::factory()->create();
        $editor = User::factory()->create();
        $editor->assignRole('Editor');
        $admin = User::factory()->create();
        $admin->assignRole('Administrator');

        $this->assertFalse($editor->can('attachAnyUser', $app));
        $this->assertFalse($editor->can('attachAnyApp', $editor));

        $this->assertTrue($admin->can('attachAnyUser', $app));
        $this->assertTrue($admin->can('attachAnyApp', $admin));
    }
}

/**
 * Un ambito che il package non conosce: serve a provare che il meccanismo è generico e non
 * tarato sull'App. Non ha una tabella — i test che lo usano non lo salvano.
 */
class AssignmentTestScope extends Model
{
    use AssignableModel;

    protected $table = 'assignment_test_scopes';

    protected $guarded = [];
}
