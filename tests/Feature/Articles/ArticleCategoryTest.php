<?php

use App\Actions\Articles\ManageArticles;
use App\Enums\ArticleCategory;
use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Events\ArticlePublished;
use App\Models\Article;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * after-deploy D61–D62: every article has one of three categories.
 */

beforeEach(function () {
    Event::fake([ArticlePublished::class]);
    $this->articles = app(ManageArticles::class);
    $this->student = Student::factory()->create();
    $this->ahmad = Teacher::factory()->create();
    $this->hasan = Teacher::factory()->create();
});

function categoryInput(array $overrides = []): array
{
    return [
        'title' => 'Sanad dan Matan',
        'body' => "## Pendahuluan\n\nKajian hadits menimbang sanad dan matan bersama-sama, bukan salah satunya saja.",
        ...$overrides,
    ];
}

test('a draft may wait for its category, but sending or publishing needs one', function () {
    $draft = $this->articles->save(null, $this->student->user, categoryInput());
    expect($draft->category)->toBeNull()
        ->and(fn () => $this->articles->submit($draft, $this->student->user))->toThrow(ValidationException::class, 'Choose a category');

    expect(fn () => $this->articles->save($draft, $this->student->user, categoryInput(['category' => 'fiqh'])))->toThrow(ValidationException::class);

    $this->articles->save($draft, $this->student->user, categoryInput(['category' => 'kajian-hadits']));
    $this->articles->submit($draft->fresh(), $this->student->user);
    expect($draft->fresh()->status)->toBe(ArticleStatus::InReview);

    $own = $this->articles->save(null, $this->ahmad->user, categoryInput());
    expect(fn () => $this->articles->publish($own, $this->ahmad->user))->toThrow(ValidationException::class, 'Choose a category');
});

test('a reviewer who approves may move the article; the author is told and the version keeps it', function () {
    $article = $this->articles->save(null, $this->student->user, categoryInput(['category' => 'kajian-umum']));
    $this->articles->submit($article, $this->student->user);

    // Asking for changes leaves the category alone.
    $this->articles->review($article->fresh(), $this->ahmad->user, false, 'Tambahkan rujukan.', ArticleCategory::Mozaik);
    expect($article->fresh()->category)->toBe(ArticleCategory::KajianUmum);

    $this->articles->submit($article->fresh(), $this->student->user);
    $this->articles->review($article->fresh(), $this->ahmad->user, true, null, ArticleCategory::KajianHadits);
    $this->articles->review($article->fresh(), $this->hasan->user, true, null, ArticleCategory::KajianHadits);

    $article->refresh();
    expect($article->status)->toBe(ArticleStatus::Published)
        ->and($article->category)->toBe(ArticleCategory::KajianHadits)
        ->and($article->versions()->sole()->category)->toBe(ArticleCategory::KajianHadits)
        // Only the reviewer who moved it is recorded as moving it.
        ->and($article->reviews()->whereNotNull('category')->pluck('reviewer_id')->all())->toBe([$this->ahmad->user->id])
        ->and($this->student->user->notifications()->get()->pluck('data.title')->contains(fn ($title) => str_contains($title, 'Category changed')))->toBeTrue();
});

test('an article from before categories gets one before it is sent again', function () {
    // As the migration leaves an article published before categories (D62).
    $article = $this->articles->save(null, $this->ahmad->user, categoryInput(['category' => 'mozaik']));
    $this->articles->publish($article, $this->ahmad->user);
    $article->forceFill(['category' => null])->save();

    $this->actingAs($this->ahmad->user)->withSession(['active_role' => Role::Teacher->value]);
    config(['services.cms.url' => 'https://cms.example/api/webhooks/siakad', 'services.cms.secret' => str_repeat('s', 40)]);

    Livewire::test('pages::articles.show', ['article' => $article->fresh()])
        ->assertSeeHtml('data-test="choose-category"')
        ->call('resend')
        ->assertHasErrors('article');

    Livewire::test('pages::articles.edit', ['article' => $article->fresh()])
        ->assertSet('category', '')
        ->set('category', 'kajian-umum')
        ->call('save')
        ->assertHasNoErrors();

    expect($article->fresh())->category->toBe(ArticleCategory::KajianUmum)->status->toBe(ArticleStatus::Draft);
    $this->articles->publish($article->fresh(), $this->ahmad->user);
    expect($article->fresh()->status)->toBe(ArticleStatus::Published);
});

test('the pages show the category and let a reviewer change it', function () {
    $article = $this->articles->save(null, $this->student->user, categoryInput(['category' => 'kajian-umum']));
    $this->articles->submit($article, $this->student->user);

    $this->actingAs($this->student->user)->withSession(['active_role' => Role::Student->value]);
    $this->get(route('articles.mine'))->assertOk()->assertSee('Kajian Umum');

    $this->actingAs($this->ahmad->user)->withSession(['active_role' => Role::Teacher->value]);
    $this->get(route('articles.review'))->assertOk()->assertSee('Kajian Umum');

    Livewire::test('pages::articles.show', ['article' => $article->fresh()])
        ->assertSee('Kajian Umum')
        ->assertSet('reviewCategory', 'kajian-umum')
        ->set('reviewCategory', 'mozaik')
        ->call('review', true)
        ->assertHasNoErrors()
        ->assertSee(__('Moved to :category', ['category' => 'Mozaik']));

    expect(Article::query()->sole()->category)->toBe(ArticleCategory::Mozaik);
});

test('the app API writes and reviews with a category', function () {
    $token = fn ($user, Role $role) => $this->withToken($user->createToken('Test')->plainTextToken)->withHeader('X-Role', $role->value);

    $id = $token($this->student->user, Role::Student)->postJson('/api/v1/articles', categoryInput(['category' => 'kajian-hadits']))
        ->assertCreated()->assertJsonPath('data.category', 'kajian-hadits')->assertJsonPath('data.category_label', 'Kajian Hadits')->json('data.id');
    $token($this->student->user, Role::Student)->postJson('/api/v1/articles', categoryInput(['category' => 'fiqh']))->assertUnprocessable()->assertJsonValidationErrors('category');
    $token($this->student->user, Role::Student)->postJson("/api/v1/articles/{$id}/submit")->assertOk();

    app('auth')->forgetGuards();
    $token($this->ahmad->user, Role::Teacher)->postJson("/api/v1/articles/{$id}/review", ['approve' => true, 'category' => 'mozaik'])
        ->assertOk()->assertJsonPath('data.category', 'mozaik')->assertJsonPath('data.reviews.0.category', 'mozaik');
});

test('a mistyped article address is not found, not a database error', function () {
    $this->actingAs($this->ahmad->user)->withSession(['active_role' => Role::Teacher->value]);

    $this->get('/articles/create')->assertNotFound();
    $this->get('/articles/abc/edit')->assertNotFound();
});
