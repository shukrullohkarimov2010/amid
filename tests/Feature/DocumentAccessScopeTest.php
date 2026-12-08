<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\User;
use App\Services\RAG\RAGService;
use App\Services\Tools\KnowledgeBaseTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Область доступа документа — не украшение, а условие чтения.
 *
 * Поле access_scope записывалось при индексации и нигде не проверялось:
 * документ, помеченный как закрытый, читали все, у кого есть база знаний,
 * то есть все роли. Хуже того, личный файл, загруженный одним пользователем
 * для разговора с чатом, индексировался в ту же общую базу и находился
 * поиском у любого другого — по вопросу, ничего общего с ним не имеющему.
 */
class DocumentAccessScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, float> */
    private array $vector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);

        $this->vector = array_fill(0, 8, 0.0);
        $this->vector[0] = 1.0;

        $llm = $this->createMock(LLMDriver::class);
        $llm->method('embed')->willReturn($this->vector);
        $this->app->instance(LLMDriver::class, $llm);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function document(string $scope, ?User $owner = null, string $category = 'policy'): Document
    {
        $document = Document::query()->create([
            'title' => 'Документ '.$scope,
            'content' => 'Содержимое '.$scope,
            'category' => $category,
            'access_scope' => $scope,
            'created_by' => $owner?->id,
            'chunks_count' => 1,
        ]);

        DocumentChunk::query()->create([
            'document_id' => $document->id,
            'content' => 'Содержимое '.$scope,
            'embedding' => $this->vector,
            'index' => 0,
        ]);

        return $document;
    }

    /**
     * @return list<string>
     */
    private function titlesFound(?User $reader): array
    {
        return array_column(app(RAGService::class)->search('любой вопрос', null, 10, $reader), 'document_title');
    }

    public function test_a_private_upload_is_found_only_by_its_owner(): void
    {
        $owner = $this->user('client');
        $other = $this->user('client');

        $this->document('private', $owner, 'upload:7');

        $this->assertSame(['Документ private'], $this->titlesFound($owner));
        $this->assertSame([], $this->titlesFound($other));
    }

    public function test_an_administrator_does_not_read_somebody_elses_private_upload(): void
    {
        $owner = $this->user('client');
        $admin = $this->user('admin');

        $this->document('private', $owner, 'upload:7');

        $this->assertSame([], $this->titlesFound($admin));
    }

    public function test_a_document_scoped_to_a_module_needs_that_module(): void
    {
        $this->document('analytics');

        $this->assertSame([], $this->titlesFound($this->user('client')));
        $this->assertSame([], $this->titlesFound($this->user('category-manager')));
        $this->assertSame(['Документ analytics'], $this->titlesFound($this->user('marketer')));
        $this->assertSame(['Документ analytics'], $this->titlesFound($this->user('admin')));
    }

    public function test_an_ordinary_knowledge_base_document_is_open_to_every_role(): void
    {
        $this->document('knowledge_base');

        foreach (['client', 'category-manager', 'marketer', 'financial-analyst', 'admin'] as $role) {
            $this->assertSame(['Документ knowledge_base'], $this->titlesFound($this->user($role)), $role);
        }
    }

    public function test_the_document_api_hides_what_the_reader_may_not_read(): void
    {
        $owner = $this->user('client');
        $stranger = $this->user('client');
        $private = $this->document('private', $owner, 'upload:7');
        $restricted = $this->document('analytics');
        $open = $this->document('knowledge_base');

        $listed = $this->actingAs($stranger)->getJson('/api/v1/documents')->assertOk()->json('data');

        $this->assertSame([$open->id], array_column($listed, 'id'));

        $this->actingAs($stranger)->getJson('/api/v1/documents/'.$private->id)->assertNotFound();
        $this->actingAs($stranger)->getJson('/api/v1/documents/'.$restricted->id)->assertNotFound();
        $this->actingAs($stranger)->getJson('/api/v1/documents/'.$open->id)->assertOk();
        $this->actingAs($owner)->getJson('/api/v1/documents/'.$private->id)->assertOk();
    }

    public function test_the_knowledge_base_tool_passes_the_reader_to_the_search(): void
    {
        $owner = $this->user('client');
        $stranger = $this->user('client');

        $this->document('private', $owner, 'upload:7');

        $tool = app(KnowledgeBaseTool::class);

        $this->assertSame([], $tool->execute(['query' => 'любой вопрос'], $stranger)['data'] ?? []);
        $this->assertNotEmpty($tool->execute(['query' => 'любой вопрос'], $owner)['data']['results'] ?? []);
    }

    public function test_an_uploaded_document_is_indexed_as_private(): void
    {
        $owner = $this->user('client');

        $document = app(RAGService::class)->indexDocument(
            title: 'Мой договор',
            content: 'Текст личного договора.',
            category: 'upload:9',
            metadata: ['created_by' => $owner->id, 'access_scope' => 'private'],
        );

        $this->assertSame('private', $document->access_scope);
        $this->assertSame([], $this->titlesFound($this->user('client')));
    }
}
