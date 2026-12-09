<?php

declare(strict_types=1);

namespace Drupal\Tests\graphql\Kernel\Framework;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Tests\graphql\Kernel\GraphQLTestBase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests cache variation and reuse for GraphQL GET responses.
 *
 * The dynamic page cache keys its entries by the route and the cache contexts
 * of the response. A GraphQL GET request carries the whole operation in the
 * query string, so every response has to vary by it.
 *
 * @group graphql
 * @runTestsInSeparateProcesses
 */
#[Group('graphql')]
#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
class DynamicPageCacheQueryArgsTest extends GraphQLTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'dynamic_page_cache',
    'graphql_persisted_queries_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->configureCachePolicy();

    $schema = <<<GQL
      schema {
        query: Query
      }
      type Query {
        field_one: String
        field_two: String
        field_three: Link
        echo(value: String!): String
      }
      type Link {
        url: String
        title: String
      }
GQL;
    $this->setUpSchema($schema);
    $this->mockResolver('Query', 'field_one', 'one');
    $this->mockResolver('Query', 'field_two', 'two');
    $this->mockResolver('Query', 'field_three', []);
    $this->mockResolver('Link', 'url', 'https://www.example.com');
    $this->mockResolver('Link', 'title', 'Example');
    $this->mockResolver('Query', 'echo', $this->builder->fromArgument('value'));
  }

  /**
   * An ad-hoc GET response varies by URL query arguments.
   */
  public function testAdHocQuery(): void {
    $this->assertQueryArgsCacheContext($this->query('{ field_one }'), ['field_one' => 'one']);
  }

  /**
   * An automatic persisted query varies by URL query arguments.
   */
  public function testAutomaticPersistedQuery(): void {
    $this->server->removeAllPersistedQueryInstances();
    $this->server->addPersistedQueryInstance(
      $this->container->get('plugin.manager.graphql.persisted_query')->createInstance('automatic_persisted_query')
    );
    $this->server->save();

    $query = 'query ($value: String!) { echo(value: $value) }';
    $extensions['persistedQuery']['sha256Hash'] = hash('sha256', $query);
    // Register the query, as a client does after PersistedQueryNotFound.
    $this->assertData(['echo' => 'a'], $this->query($query, NULL, ['value' => 'a'], $extensions, FALSE, Request::METHOD_POST));

    $this->assertQueryArgsCacheContext($this->query(NULL, NULL, ['value' => 'b'], $extensions), ['echo' => 'b']);
  }

  /**
   * A persisted query ID varies the response by URL query arguments.
   *
   * Sending a query id does not need the permission to execute arbitrary
   * queries.
   */
  public function testPersistedQueryId(): void {
    $this->server->removeAllPersistedQueryInstances();
    $this->server->addPersistedQueryInstance(
      $this->container->get('plugin.manager.graphql.persisted_query')->createInstance('persisted_query_plugin_three')
    );
    $this->server->save();

    $this->assertQueryArgsCacheContext($this->query('query_1', NULL, [], [], TRUE), ['field_three' => ['url' => 'https://www.example.com']]);
  }

  /**
   * The operation name selects the operation and must vary the response.
   */
  public function testOperationName(): void {
    $document = 'query One { field_one } query Two { field_two }';
    $this->assertQueryArgsCacheContext($this->query($document, NULL, [], [], FALSE, Request::METHOD_GET, 'Two'), ['field_two' => 'two']);
  }

  /**
   * An identical GET is still served from the dynamic page cache.
   */
  public function testIdenticalRequestIsCached(): void {
    $first = $this->query('{ field_one }');
    $this->assertQueryArgsCacheContext($first, ['field_one' => 'one']);
    $this->assertSame('MISS', $first->headers->get('X-Drupal-Dynamic-Cache'));

    $second = $this->query('{ field_one }');
    $this->assertData(['field_one' => 'one'], $second);
    $this->assertSame('HIT', $second->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * Asserts a successful response that varies by URL query arguments.
   */
  protected function assertQueryArgsCacheContext(Response $response, array $expected): void {
    $this->assertData($expected, $response);
    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertContains('url.query_args', $response->getCacheableMetadata()->getCacheContexts());
  }

  /**
   * Asserts a successful response with the given data.
   */
  protected function assertData(array $expected, Response $response): void {
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $expected], json_decode($response->getContent(), TRUE));
  }

}
