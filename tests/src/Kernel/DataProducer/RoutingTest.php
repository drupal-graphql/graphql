<?php

declare(strict_types=1);

namespace Drupal\Tests\graphql\Kernel\DataProducer;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Url;
use Drupal\Tests\graphql\Kernel\GraphQLTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\redirect\Entity\Redirect;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Data producers Routing test class.
 *
 * @group graphql
 */
#[Group('graphql')]
#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
class RoutingTest extends GraphQLTestBase {

  /**
   * The redirect storage.
   */
  protected EntityStorageInterface $redirectStorage;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'redirect',
    'path_alias',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    // @todo Redirect's admin view omits the default table CSS class on Drupal
    // 11.5 causing a deprecation notice. Silence it. Remove this code once
    // Redirect module is fixed.
    $previousHandler = set_error_handler(NULL);
    restore_error_handler();
    set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($previousHandler): bool {
      if ($severity === E_USER_DEPRECATED && str_starts_with($message, 'The update to add a default table CSS class for view "redirect" is deprecated ')) {
        return TRUE;
      }
      return $previousHandler === NULL ? FALSE : (bool) $previousHandler($severity, $message, $file, $line);
    });
    try {
      $this->installConfig(['redirect']);
    }
    finally {
      restore_error_handler();
    }

    // @phpstan-ignore-next-line Using the storage in tests is perfectly fine.
    $this->redirectStorage = $this->container->get('entity_type.manager')->getStorage('redirect');
  }

  /**
   * @covers \Drupal\graphql\Plugin\GraphQL\DataProducer\Routing\RouteLoad::resolve
   */
  public function testRouteLoad(): void {
    $result = $this->executeDataProducer('route_load', [
      'path' => '/user/logout',
    ]);

    $this->assertInstanceOf(Url::class, $result);
    $this->assertSame('user.logout', $result->getRouteName());

    // Test route_load with redirect to an internal URL.
    NodeType::create([
      'type' => 'test',
      'name' => 'Test',
    ])->save();
    $node = Node::create([
      'title' => 'Node',
      'type' => 'test',
    ]);
    $node->save();
    $nodeUrl = $node->toUrl()->toString();

    $redirect = $this->redirectStorage->create();
    assert($redirect instanceof Redirect);
    $redirect->setSource('internal-url');
    $redirect->setRedirect($nodeUrl);
    $redirect->save();

    $result = $this->executeDataProducer('route_load', [
      'path' => 'internal-url',
    ]);

    $this->assertInstanceOf(Url::class, $result);
    $this->assertEquals($nodeUrl, $result->toString());

    $redirect = $this->redirectStorage->create();
    assert($redirect instanceof Redirect);
    $redirect->setSource('external-url');
    $redirect->setRedirect('https://example.com');
    $redirect->save();

    $result = $this->executeDataProducer('route_load', [
      'path' => 'external-url',
    ]);

    $this->assertNull($result, 'Route to external URL should not be found.');
  }

  /**
   * @covers \Drupal\graphql\Plugin\GraphQL\DataProducer\Routing\RouteLoad::resolve
   */
  public function testRedirectRouteLoad(): void {
    $redirect = $this->redirectStorage->create();
    assert($redirect instanceof Redirect);
    $redirect->setSource('redirect-url');
    $redirect->setRedirect('user/logout');
    $redirect->save();

    $result = $this->executeDataProducer('route_load', [
      'path' => '/redirect-url',
    ]);

    $this->assertInstanceOf(Url::class, $result);
    $this->assertSame('user.logout', $result->getRouteName());

    $redirect = $this->redirectStorage->create();
    assert($redirect instanceof Redirect);
    $redirect->setSource('redirect-url2');
    $redirect->setRedirect('user/logout');
    $redirect->setLanguage('de');
    $redirect->save();

    $result = $this->executeDataProducer('route_load', [
      'path' => '/redirect-url2',
      'language' => 'de',
    ]);

    $this->assertInstanceOf(Url::class, $result);
    $this->assertSame('user.logout', $result->getRouteName());
  }

  /**
   * @covers \Drupal\graphql\Plugin\GraphQL\DataProducer\Routing\Url\UrlPath::resolve
   */
  public function testUrlPath(): void {
    $pathValidator = $this->container->get('path.validator');
    $url = $pathValidator->getUrlIfValidWithoutAccessCheck('/user/logout');

    $result = $this->executeDataProducer('url_path', [
      'url' => $url,
    ]);

    // Starting with Drupal 10.3 the URL has a token at the end, ignore that.
    $this->assertStringStartsWith('/user/logout', $result);
  }

  /**
   * @covers \Drupal\graphql\Plugin\GraphQL\DataProducer\Routing\Url\UrlPath::resolve
   */
  public function testUrlNotFound(): void {
    $result = $this->executeDataProducer('route_load', [
      // cspell:ignore idontexist
      'path' => '/idontexist',
    ]);

    // $this->assertContains('4xx-response', $metadata->getCacheTags());
    $this->assertNull($result);
  }

}
