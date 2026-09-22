<?php

namespace Tests\Feature\Rag;

use App\Models\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Collection::generateSlug: fallback «baza» для имён без транслитерируемых
 * символов (эмодзи, иероглифы) и рост числового суффикса при серии коллизий.
 */
final class CollectionSlugTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Имя без ASCII/кириллицы даёт fallback-слаг «baza».
     */
    public function test_name_without_latin_chars_falls_back_to_baza(): void
    {
        $this->assertSame('baza', Collection::generateSlug('📚🔑'));
        $this->assertSame('baza', Collection::generateSlug('知识库'));
    }

    /**
     * Занятый fallback-слаг тоже получает числовой суффикс.
     */
    public function test_baza_fallback_gets_suffix_when_taken(): void
    {
        Collection::factory()->create(['slug' => 'baza']);

        $this->assertSame('baza-2', Collection::generateSlug('知识库'));
    }

    /**
     * Серия коллизий: суффикс растёт до первого свободного (-2, -3).
     */
    public function test_sequential_collisions_increment_suffix(): void
    {
        Collection::factory()->create(['slug' => 'reglamenty']);
        $this->assertSame('reglamenty-2', Collection::generateSlug('Регламенты'));

        Collection::factory()->create(['slug' => 'reglamenty-2']);
        $this->assertSame('reglamenty-3', Collection::generateSlug('Регламенты'));
    }
}
