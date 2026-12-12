<?php

namespace Unit\app\Domain\Wiki\Hxcontrollers;

use Leantime\Core\Http\IncomingRequest;
use Leantime\Core\UI\Template;
use Leantime\Domain\Wiki\Hxcontrollers\ArticleActivity;
use Leantime\Domain\Wiki\Models\Article;
use Leantime\Domain\Wiki\Services\Wiki as WikiService;
use Unit\TestCase;

class ArticleActivityTest extends TestCase
{
    use \Codeception\Test\Feature\Stub;

    private function article(): Article
    {
        $article = new Article;
        $article->created = '2026-11-01 10:00:00';
        $article->firstname = 'Ada';
        $article->lastname = 'Lovelace';
        $article->profileId = 'profile-1';

        return $article;
    }

    private function activityFor(array $auditActivity): array
    {
        $request = IncomingRequest::create('/hx/wiki/articleActivity/get', 'GET', ['articleId' => 42]);
        /** @var array<string, mixed> $assigned */
        $assigned = [];
        $tpl = $this->make(Template::class, [
            'assign' => function (string $name, $value) use (&$assigned): void {
                $assigned[$name] = $value;
            },
        ]);
        $wikiService = $this->make(WikiService::class, [
            'getArticle' => fn () => $this->article(),
            'getArticleActivity' => fn () => $auditActivity,
        ]);

        $controller = (new \ReflectionClass(ArticleActivity::class))->newInstanceWithoutConstructor();
        foreach (['incomingRequest' => $request, 'tpl' => $tpl] as $property => $value) {
            $reflection = new \ReflectionProperty(ArticleActivity::class, $property);
            $reflection->setAccessible(true);
            $reflection->setValue($controller, $value);
        }
        $controller->init($wikiService);
        $controller->get();

        $this->assertArrayHasKey('activity', $assigned);
        $this->assertIsArray($assigned['activity']);

        return $assigned['activity'];
    }

    public function test_create_audit_event_is_not_duplicated_by_baseline(): void
    {
        $activity = $this->activityFor([
            [
                'type' => 'audit',
                'action' => 'article.create',
                'date' => '2026-11-01 10:00:00',
                'firstname' => 'Ada',
                'lastname' => 'Lovelace',
                'profileId' => 'profile-1',
                'values' => ['title' => 'First article'],
            ],
        ]);

        $this->assertSame(['article.create'], array_column($activity, 'action'));
        $this->assertSame(['audit'], array_column($activity, 'type'));
    }

    public function test_creation_baseline_remains_when_audit_create_event_is_missing(): void
    {
        $activity = $this->activityFor([
            [
                'type' => 'audit',
                'action' => 'article.title',
                'date' => '2026-11-02 10:00:00',
                'firstname' => 'Ada',
                'lastname' => 'Lovelace',
                'profileId' => 'profile-1',
                'values' => ['from' => 'Old', 'to' => 'New'],
            ],
        ]);

        $this->assertSame(['article.title', 'article.create'], array_column($activity, 'action'));
        $this->assertSame(['audit', 'baseline'], array_column($activity, 'type'));
        $this->assertSame('2026-11-01 10:00:00', $activity[1]['date']);
    }
}
