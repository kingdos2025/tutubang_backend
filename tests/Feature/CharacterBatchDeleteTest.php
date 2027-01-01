<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CharacterBatchDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'creator'): User
    {
        // SQLite 下枚举默认值可能不生效，显式写入 active，避免被 active 中间件判定为禁用。
        return User::factory()->create(['status' => 'active', 'role' => $role]);
    }

    private function makeCharacter(User $creator, array $attributes = []): Character
    {
        return Character::create(array_merge([
            'name' => '批量删除测试角色',
            'creator_id' => $creator->id,
            'status' => 'draft',
            'visibility' => 'private',
        ], $attributes));
    }

    public function test_admin_can_batch_delete_characters_from_multiple_creators(): void
    {
        $admin = $this->makeUser('super_admin');
        $creatorA = $this->makeUser();
        $creatorB = $this->makeUser();
        $first = $this->makeCharacter($creatorA, ['name' => '角色 A']);
        $second = $this->makeCharacter($creatorB, ['name' => '角色 B']);
        $kept = $this->makeCharacter($creatorA, ['name' => '保留的角色']);

        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/characters/batch-delete', [
            'ids' => [$first->id, $second->id],
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.deleted_count', 2)
            ->assertJsonPath('data.deleted_ids', [$first->id, $second->id]);

        $this->assertSoftDeleted('characters', ['id' => $first->id]);
        $this->assertSoftDeleted('characters', ['id' => $second->id]);
        $this->assertDatabaseHas('characters', ['id' => $kept->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'character.batch_delete',
            'target_type' => 'character',
            'user_id' => $admin->id,
        ]);
    }

    public function test_owner_cannot_batch_delete_another_creators_character(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $own = $this->makeCharacter($owner, ['name' => '自己的角色']);
        $foreign = $this->makeCharacter($other, [
            'name' => '他人的公开角色',
            'status' => 'published',
            'visibility' => 'public',
        ]);

        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/characters/batch-delete', [
            'ids' => [$own->id, $foreign->id],
        ])->assertForbidden();

        $this->assertDatabaseHas('characters', ['id' => $own->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('characters', ['id' => $foreign->id, 'deleted_at' => null]);

        $this->postJson('/api/v1/characters/batch-delete', [
            'ids' => [$own->id],
        ])->assertOk()->assertJsonPath('data.deleted_count', 1);

        $this->assertSoftDeleted('characters', ['id' => $own->id]);
    }

    public function test_batch_delete_rejects_missing_ids_and_invalid_payloads_atomically(): void
    {
        $admin = $this->makeUser('super_admin');
        $existing = $this->makeCharacter($admin, ['name' => '仍然存在']);

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/characters/batch-delete', [
            'ids' => [$existing->id, 999999],
        ])->assertNotFound();

        $this->assertDatabaseHas('characters', ['id' => $existing->id, 'deleted_at' => null]);

        $this->postJson('/api/v1/characters/batch-delete', ['ids' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->postJson('/api/v1/characters/batch-delete', [
            'ids' => range(1, 101),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
    }
}
