<?php

namespace Wm\WmPackage\Tests\Feature;

use App\Models\User;
use Illuminate\Http\Request;
use Wm\WmPackage\Models\App;
use Wm\WmPackage\Nova\ActionResource;
use Wm\WmPackage\Services\RolesAndPermissionsService;
use Wm\WmPackage\Tests\TestCase;
use Wm\WmPackage\TrailRegistry\Policies\TrailRegistryPolicy;

/**
 * Le due Resource che prima della oc:9158 non avevano policy, il Catasto passato al permesso
 * e la visibilità del log.
 */
class UserAndAppPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RolesAndPermissionsService::seedDatabase();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user->fresh();
    }

    /** R13 — ciascuno vede e modifica sé stesso. */
    public function test_ciascuno_vede_e_modifica_se_stesso(): void
    {
        $editor = $this->user('Editor');

        $this->assertTrue($editor->can('view', $editor));
        $this->assertTrue($editor->can('update', $editor));
    }

    /** R13 — la scheda di un altro utente non è più aperta a chiunque entri in Nova. */
    public function test_senza_permesso_non_si_tocca_la_scheda_di_un_altro(): void
    {
        $editor = $this->user('Editor');
        $altro = $this->user('Validator');

        $this->assertFalse($editor->can('view', $altro));
        $this->assertFalse($editor->can('update', $altro));
        $this->assertFalse($editor->can('delete', $altro));
    }

    /** R13 — con il permesso sì. */
    public function test_con_il_permesso_si_gestiscono_gli_altri_utenti(): void
    {
        $editor = $this->user('Editor');
        $editor->givePermissionTo(['view_user', 'edit_user', 'delete_user']);
        $editor = $editor->fresh();
        $altro = $this->user('Validator');

        $this->assertTrue($editor->can('view', $altro));
        $this->assertTrue($editor->can('update', $altro));
        $this->assertTrue($editor->can('delete', $altro));
    }

    /** R13 — l'app la configura l'owner; agli altri serve il permesso. */
    public function test_l_app_la_modifica_l_owner_o_chi_ha_il_permesso(): void
    {
        $owner = $this->user('Editor');
        $app = App::factory()->create(['user_id' => $owner->id]);
        $estraneo = $this->user('Editor');

        $this->assertTrue($owner->can('update', $app));
        $this->assertFalse($estraneo->can('update', $app));

        $estraneo->givePermissionTo('manage-assignments');

        $this->assertTrue($estraneo->fresh()->can('update', $app));
    }

    /** R13 — cancellare un'app resta agli amministratori. */
    public function test_cancellare_un_app_resta_agli_amministratori(): void
    {
        $owner = $this->user('Editor');
        $app = App::factory()->create(['user_id' => $owner->id]);

        $this->assertFalse($owner->can('delete', $app));
        $this->assertTrue($this->user('Administrator')->can('delete', $app));
    }

    /** R11 — il Catasto guarda il permesso, e nasce assegnato ai due ruoli di prima. */
    public function test_il_catasto_segue_il_permesso(): void
    {
        $this->assertTrue(TrailRegistryPolicy::allows($this->user('Administrator')));
        $this->assertTrue(TrailRegistryPolicy::allows($this->user('Editor')));
        $this->assertFalse(TrailRegistryPolicy::allows($this->user('Validator')));
        $this->assertFalse(TrailRegistryPolicy::allows(null));

        $validator = $this->user('Validator');
        $validator->givePermissionTo(TrailRegistryPolicy::PERMISSION);

        $this->assertTrue(TrailRegistryPolicy::allows($validator->fresh()));
    }

    /** R9 — il log lo legge chi ha `view-action-log`: chi possiede l'app, non chi ci lavora. */
    public function test_il_log_e_riservato_a_chi_ha_il_permesso(): void
    {
        foreach (['Administrator' => true, 'Editor' => true, 'Validator' => false, 'EcEditor' => false] as $role => $atteso) {
            $request = Request::create('/nova');
            $user = $this->user($role);
            $request->setUserResolver(fn () => $user);

            $this->assertSame(
                $atteso,
                ActionResource::authorizedToViewAny($request),
                "il ruolo {$role} non si comporta come previsto sul log"
            );
        }
    }

    /** R9 — e uno shard lo apre a un altro ruolo dando il permesso, senza estendere la Resource. */
    public function test_il_permesso_apre_il_log_a_un_altro_ruolo(): void
    {
        $validator = $this->user('Validator');
        $validator->givePermissionTo(RolesAndPermissionsService::VIEW_ACTION_LOG);

        $request = Request::create('/nova');
        $fresh = $validator->fresh();
        $request->setUserResolver(fn () => $fresh);

        $this->assertTrue(ActionResource::authorizedToViewAny($request));
    }

    /** R9 — «Cosa è cambiato» mostra la chiave cambiata e tace sul resto. */
    public function test_il_campo_del_log_mostra_le_sole_chiavi_cambiate(): void
    {
        $event = new \Laravel\Nova\Actions\ActionEvent;
        $event->original = ['properties' => json_encode(['ref' => 'A-1', 'excerpt' => ['de' => null]])];
        $event->changes = ['properties' => json_encode(['ref' => 'A-2', 'excerpt' => ['de' => null]])];

        $resource = new ActionResource($event);
        $method = new \ReflectionMethod($resource, 'changedKeys');
        $method->setAccessible(true);

        $this->assertSame(['properties.ref' => 'A-1 → A-2'], $method->invoke($resource));
    }

    /** R9 — un salvataggio che non cambia niente lo dice. */
    public function test_il_campo_del_log_dice_quando_non_e_cambiato_niente(): void
    {
        $same = ['properties' => json_encode(['ref' => 'A-1'])];

        $event = new \Laravel\Nova\Actions\ActionEvent;
        $event->original = $same;
        $event->changes = $same;

        $resource = new ActionResource($event);
        $method = new \ReflectionMethod($resource, 'changedKeys');
        $method->setAccessible(true);

        $this->assertSame([__('No field changed') => ''], $method->invoke($resource));
    }
}
