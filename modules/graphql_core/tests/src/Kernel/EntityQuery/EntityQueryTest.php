<?php

namespace Drupal\Tests\graphql_core\Kernel\EntityQuery;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\graphql_core\Kernel\GraphQLContentTestBase;
use GraphQL\Server\OperationParams;

/**
 * Test entity query support in GraphQL.
 *
 * @group graphql_core
 */
class EntityQueryTest extends GraphQLContentTestBase {

  /**
   * {@inheritdoc}
   */
  public static $modules = [
    'graphql_entity_query_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createContentType(['type' => 'a']);
    $this->createContentType(['type' => 'b']);
  }

  /**
   * Test that entity queries work.
   */
  public function testEntityQuery() {
    $a = $this->createNode([
      'title' => 'Node A',
      'type' => 'a',
    ]);

    $b = $this->createNode([
      'title' => 'Node B',
      'type' => 'a',
    ]);

    $c = $this->createNode([
      'title' => 'Node C',
      'type' => 'a',
    ]);

    $d = $this->createNode([
      'title' => 'Node D',
      'type' => 'b',
    ]);

    $a->save();
    $b->save();
    $c->save();
    $d->save();

    // @todo Check cache metadata.
    $metadata = $this->defaultCacheMetaData();
    $metadata->addCacheContexts(['user.node_grants:view']);
    $metadata->addCacheTags([
      'node:' . $a->id(),
      'node:' . $b->id(),
      'node:' . $c->id(),
      'node:' . $d->id(),
      'node_list',
    ]);

    $this->assertResults($this->getQueryFromFile('entity_query.gql'), [], [
      'a' => [
        'entities' => [
          ['uuid' => $a->uuid()],
          ['uuid' => $b->uuid()],
          ['uuid' => $c->uuid()],
        ],
        'count' => 3,
      ],
      'b' => [
        'entities' => [
          ['uuid' => $d->uuid()],
        ],
        'count' => 1,
      ],
      'limit' => [
        'entities' => [
          ['uuid' => $a->uuid()],
          ['uuid' => $b->uuid()],
        ],
        'count' => 3,
      ],
      'offset' => [
        'entities' => [
          ['uuid' => $b->uuid()],
          ['uuid' => $c->uuid()],
        ],
        'count' => 3,
      ],
      'offset_limit' => [
        'entities' => [
          ['uuid' => $b->uuid()],
        ],
        'count' => 3,
      ],
      'all_nodes' => [
        'entities' => [
          ['uuid' => $a->uuid()],
          ['uuid' => $b->uuid()],
          ['uuid' => $c->uuid()],
          ['uuid' => $d->uuid()],
        ],
        'count' => 4,
      ],
    ], $metadata);
  }

  /**
   * Make sure entity filters are properly secured.
   */
  public function testFilterSecurity() {
    $this->assertQueryError(
      'query { userQuery (filter: { conditions: [ { field: "pass", value: "foo" } ] }) { count } }',
      "Access to the 'pass' field is not allowed."
    );
    $this->assertQueryError(
      'query { userQuery (sort: [ { field: "pass" } ]) { count } }',
      "Access to the 'pass' field is not allowed."
    );
  }

  /**
   * Make sure filters and sorts cannot cross entity references.
   */
  public function testReferenceSecurity() {
    $node = $this->createNode(['title' => 'Node A', 'type' => 'a']);

    $paths = [
      'uid.pass',
      'uid.entity.pass',
      'uid.entity:user.pass',
      'uid.target_id.entity',
      'uid.0.target_id',
    ];

    foreach ($paths as $path) {
      $message = sprintf("Filtering or sorting across entity references is not allowed ('%s').", $path);
      $filter = sprintf('filter: { conditions: [ { field: "%s", value: "$%%", operator: LIKE } ] }', $path);
      $sort = sprintf('sort: [ { field: "%s" } ]', $path);

      $this->assertQueryError(sprintf('query { nodeQuery (%s) { count } }', $filter), $message);
      $this->assertQueryError(sprintf('query { nodeQuery (%s) { count } }', $sort), $message);

      // The secure entityQueryExclusive field shares the same filter and sort
      // handling.
      $this->assertQueryError(sprintf('query { nodeById (id: "%s") { entityQueryExclusive (%s) { count } } }', $node->id(), $filter), $message);
      $this->assertQueryError(sprintf('query { nodeById (id: "%s") { entityQueryExclusive (%s) { count } } }', $node->id(), $sort), $message);
    }
  }

  /**
   * Make sure field access is required on every bundle that has the field.
   */
  public function testFieldAccessOnEveryBundle() {
    foreach (['field_public', 'field_secret'] as $fieldName) {
      FieldStorageConfig::create([
        'field_name' => $fieldName,
        'entity_type' => 'node',
        'type' => 'string',
      ])->save();
      foreach (['a', 'b'] as $bundle) {
        FieldConfig::create([
          'field_name' => $fieldName,
          'entity_type' => 'node',
          'bundle' => $bundle,
        ])->save();
      }
    }

    // "field_secret" is only denied on bundle "b".
    $this->assertQueryError(
      'query { nodeQuery (filter: { conditions: [ { field: "field_secret", value: "foo" } ] }) { count } }',
      "Access to the 'field_secret' field is not allowed."
    );
    $this->assertQueryError(
      'query { nodeQuery (sort: [ { field: "field_secret" } ]) { count } }',
      "Access to the 'field_secret' field is not allowed."
    );

    $result = $this->runQuery('query { nodeQuery (filter: { conditions: [ { field: "field_public", value: "foo" } ] }, sort: [ { field: "field_public" } ]) { count } }');
    $this->assertSame([], $result->errors);
  }

  /**
   * Make sure filters and sorts on accessible fields keep working.
   */
  public function testAllowedFiltersAndSorts() {
    $this->createNode(['title' => 'Node B', 'type' => 'a']);
    $a = $this->createNode(['title' => 'Node A', 'type' => 'a']);
    $this->createNode(['title' => 'Node C', 'type' => 'b']);

    $query = 'query {
      nodeQuery (
        filter: { conditions: [ { field: "type", value: "a" }, { field: "uid.target_id", value: "0" } ] },
        sort: [ { field: "title", direction: ASC } ]
      ) {
        entities { entityLabel }
      }
      nodeById (id: "' . $a->id() . '") {
        entityQueryExclusive (sort: [ { field: "title" } ], bundles: ALL) {
          entities { entityLabel }
        }
      }
    }';

    $result = $this->runQuery($query);
    $this->assertSame([], $result->errors);
    $data = $result->toArray()['data'];
    $this->assertEquals([
      ['entityLabel' => 'Node A'],
      ['entityLabel' => 'Node B'],
    ], $data['nodeQuery']['entities']);
    $this->assertEquals([
      ['entityLabel' => 'Node C'],
      ['entityLabel' => 'Node B'],
    ], $data['nodeById']['entityQueryExclusive']['entities']);
  }

  /**
   * Runs a query against the default schema.
   *
   * @param string $query
   *   The query string.
   *
   * @return \Drupal\graphql\GraphQL\Execution\QueryResult
   *   The query result.
   */
  protected function runQuery($query) {
    return $this->graphQlProcessor()->processQuery(
      $this->getDefaultSchema(),
      OperationParams::create(['query' => $query])
    );
  }

  /**
   * Asserts that a query returns a given error message.
   *
   * @param string $query
   *   The query string.
   * @param string $message
   *   The expected error message.
   */
  protected function assertQueryError($query, $message) {
    $messages = array_map(function ($error) {
      return $error->getMessage();
    }, $this->runQuery($query)->errors);
    $this->assertContains($message, $messages, sprintf("Query: %s\nErrors: %s", $query, implode(', ', $messages)));
  }

}
