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
 * Tests that the dynamic page cache does not mix up GraphQL GET responses.
 *
 * The dynamic page cache keys its entries by the route and the cache contexts
 * of the response. A GraphQL GET request carries the whole operation in the
 * query string, so every response has to vary by it.
 *
 * @group graphql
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
   * An ad-hoc GET must not be answered with another ad-hoc GET's response.
   */
  public function testAdHocQueries(): void {
    $this->assertData(['field_one' => 'one'], $this->query('{ field_one }'));
    $this->assertData(['field_two' => 'two'], $this->query('{ field_two }'));
  }

  /**
   * An ad-hoc GET must not answer an automatic persisted query.
   */
  public function testAdHocQueryThenAutomaticPersistedQuery(): void {
    $this->server->removeAllPersistedQueryInstances();
    $this->server->addPersistedQueryInstance(
      $this->container->get('plugin.manager.graphql.persisted_query')->createInstance('automatic_persisted_query')
    );
    $this->server->save();

    $query = 'query ($value: String!) { echo(value: $value) }';
    $extensions['persistedQuery']['sha256Hash'] = hash('sha256', $query);
    // Register the query, as a client does after PersistedQueryNotFound.
    $this->assertData(['echo' => 'a'], $this->query($query, NULL, ['value' => 'a'], $extensions, FALSE, Request::METHOD_POST));

    $this->assertData(['field_one' => 'one'], $this->query('{ field_one }'));
    $this->assertData(['echo' => 'b'], $this->query(NULL, NULL, ['value' => 'b'], $extensions));
  }

  /**
   * Persisted query ids must not share an entry.
   *
   * Sending a query id does not need the permission to execute arbitrary
   * queries.
   */
  public function testPersistedQueryIds(): void {
    $this->server->removeAllPersistedQueryInstances();
    $this->server->addPersistedQueryInstance(
      $this->container->get('plugin.manager.graphql.persisted_query')->createInstance('persisted_query_plugin_three')
    );
    $this->server->save();

    $this->assertData(['field_three' => ['url' => 'https://www.example.com']], $this->query('query_1', NULL, [], [], TRUE));
    $this->assertData(['field_three' => ['url' => 'https://www.example.com', 'title' => 'Example']], $this->query('query_2', NULL, [], [], TRUE));
  }

  /**
   * The operation name selects the operation and must vary the response.
   */
  public function testOperationName(): void {
    $document = 'query One { field_one } query Two { field_two }';
    $this->assertData(['field_one' => 'one'], $this->query($document, NULL, [], [], FALSE, Request::METHOD_GET, 'One'));
    $this->assertData(['field_two' => 'two'], $this->query($document, NULL, [], [], FALSE, Request::METHOD_GET, 'Two'));
  }

  /**
   * An identical GET is still served from the dynamic page cache.
   */
  public function testIdenticalRequestIsCached(): void {
    $first = $this->query('{ field_one }');
    $this->assertData(['field_one' => 'one'], $first);
    $this->assertSame('MISS', $first->headers->get('X-Drupal-Dynamic-Cache'));
    $this->assertInstanceOf(CacheableResponseInterface::class, $first);
    $this->assertContains('url.query_args', $first->getCacheableMetadata()->getCacheContexts());

    $second = $this->query('{ field_one }');
    $this->assertData(['field_one' => 'one'], $second);
    $this->assertSame('HIT', $second->headers->get('X-Drupal-Dynamic-Cache'));
  }

  /**
   * Asserts a successful response with the given data.
   */
  protected function assertData(array $expected, Response $response): void {
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['data' => $expected], json_decode($response->getContent(), TRUE));
  }

}
