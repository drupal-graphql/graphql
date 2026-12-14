<?php

declare(strict_types=1);

namespace Drupal\Tests\graphql\Kernel;

use Drupal\graphql\GraphQL\ResolverRegistry;
use Drupal\graphql\Plugin\GraphQL\Schema\ComposableSchema;
use Drupal\graphql\Plugin\SchemaExtensionPluginInterface;
use Drupal\graphql\Plugin\SchemaExtensionPluginManager;
use GraphQL\Language\Source;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the alterable schema.
 *
 * @group graphql
 */
#[Group('graphql')]
#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
class AlterableSchemaTest extends GraphQLTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'graphql_alterable_schema_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $schema = <<<GQL
      schema {
        query: Query
      }
      type Query {
        alterableQuery(id: Int): Result
      }
      type Result {
        id: Int
      }
    GQL;

    $this->setUpSchema($schema);
    $this->mockResolver('Query', 'alterableQuery', static function () {
      return ['id' => 1];
    });
  }

  /**
   * Test if schema altering data is working and arg id is required.
   */
  public function testSchemaAlteredQueryArgumentToRequired(): void {
    $result = $this->query('query { alterableQuery { id } }');
    $this->assertSame(200, $result->getStatusCode());
    // Here should be error that query argument data is required.
    $this->assertSame([
      'errors' => [
        0 => [
          'message' => 'Field "alterableQuery" argument "id" of type "Int!" is required but not provided.',
          'locations' => [
            0 => [
              'line' => 1,
              'column' => 9,
            ],
          ],
        ],
      ],
    ], json_decode($result->getContent(), TRUE));
  }

  /**
   * Test if schema extension altering is working and arg position is non-null.
   */
  public function testSchemaExtensionAlteredQueryResultPropertyToNonNull(): void {
    $result = $this->query('query { alterableQuery(id: 1) { id, position } }');
    $this->assertSame(200, $result->getStatusCode());
    // Here should be error that query result position variable cannot be null.
    // This leads to the internal server error with reference to the variable.
    $this->assertSame([
      'errors' => [
        0 => [
          'message' => 'Internal server error',
          'locations' => [
            0 => [
              'line' => 1,
              'column' => 37,
            ],
          ],
          'path' => [
            'alterableQuery',
            // Reference to our variable in the error.
            'position',
          ],
        ],
      ],
      'data' => [
        'alterableQuery' => NULL,
      ],
    ], json_decode($result->getContent(), TRUE));
  }

  /**
   * Test if schema extension altering is working with empty extensions.
   */
  public function testEmptySchemaExtensionAlteredQueryResultPropertyAdded(): void {
    $result = $this->query('query { alterableQuery(id: 1) { id, empty } }');
    $this->assertSame(200, $result->getStatusCode());
    // Here should be error that query result empty variable cannot be null.
    // This leads to the internal server error with reference to the variable.
    $this->assertSame([
      'errors' => [
        0 => [
          'message' => 'Internal server error',
          'locations' => [
            0 => [
              'line' => 1,
              'column' => 37,
            ],
          ],
          'path' => [
            'alterableQuery',
            // Reference to our variable in the error.
            'empty',
          ],
        ],
      ],
      'data' => [
        'alterableQuery' => NULL,
      ],
    ], json_decode($result->getContent(), TRUE));
  }

  /**
   * {@inheritdoc}
   */
  protected function mockSchema($id, $schema, array $extensions = []): void {
    /** @var \PHPUnit\Framework\MockObject\MockObject $extensionManager */
    $extensionManager = $this->getMockBuilder(SchemaExtensionPluginManager::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getExtensions', 'createInstance'])
      ->getMock();

    // Adds extra extension in order to test alter extension data event.
    $extensions['graphql_alterable_schema_test'] = $this->getMockBuilder(SchemaExtensionPluginInterface::class)
      ->getMock();

    $extensions['graphql_alterable_schema_test']
      ->method('getBaseDefinition')
      ->willReturn(NULL);

    // @todo Remove this expectation when Mago recognizes PHPUnit TestCase::name().
    // @mago-expect analysis:possibly-non-existent-method
    switch ($this->name()) {
      case 'testEmptySchemaExtensionAlteredQueryResultPropertyAdded':
        $extensionDefinition = NULL;
        break;

      default:
        $extensionDefinition = new Source(<<<GQL
          extend type Result {
            position: Int
          }
        GQL);
        break;
    }

    $extensions['graphql_alterable_schema_test']
      ->method('getExtensionDefinition')
      ->willReturn($extensionDefinition);

    $extensionManager
      ->method('getExtensions')
      ->willReturn($extensions);
    $extensionManager
      ->method('createInstance')
      ->willReturn($extensions['graphql_alterable_schema_test']);

    // Replace mock schema with our own implementation.
    $this->schema = $this->getMockBuilder(ComposableSchema::class)
      ->setConstructorArgs([
        [
          'extensions' => ['graphql_alterable_schema_test' => 'graphql_alterable_schema_test'],
          'server_id' => 'test_server',
        ],
        $id,
        [],
        $this->container->get('cache.graphql.ast'),
        $this->container->get('module_handler'),
        $extensionManager,
        ['development' => FALSE],
        $this->container->get('event_dispatcher'),
      ])
      ->onlyMethods(['getSchemaDefinition', 'getResolverRegistry'])
      ->getMock();

    $this->schema
      ->method('getSchemaDefinition')
      ->willReturn(new Source($schema));

    $this->registry = new ResolverRegistry();
    $this->schema
      ->method('getResolverRegistry')
      ->willReturn($this->registry);
  }

}
