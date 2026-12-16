<?php

declare(strict_types=1);

namespace Drupal\Tests\graphql\Kernel\DataProducer\Entity;

use Drupal\Tests\graphql\Kernel\GraphQLTestBase;
use GraphQL\Error\UserError;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Test class for the entity_query data producer.
 *
 * @group graphql
 */
#[Group('graphql')]
#[RunTestsInSeparateProcesses]
#[AllowMockObjectsWithoutExpectations]
class EntityQueryTest extends GraphQLTestBase {

  /**
   * Test that invalid filter operator are rejected.
   */
  public function testInvalidFilterOperator(): void {
    $this->expectException(UserError::class);
    $this->expectExceptionMessage("Invalid condition operator 'invalid' for field 'title'.");
    $this->executeDataProducer('entity_query', [
      'type' => 'node',
      'conditions' => [
        [
          'field' => 'title',
          'value' => 'test',
          'operator' => 'invalid',
        ],
      ],
      'allowed_filters' => ['title'],
    ]);
  }

  /**
   * Tests that sorts on fields that are not allowed are rejected.
   */
  public function testDisallowedSort(): void {
    $this->expectException(UserError::class);
    $this->expectExceptionMessage("Field 'uid.entity.mail' is not allowed as sort.");
    $this->executeDataProducer('entity_query', [
      'type' => 'node',
      'sorts' => [
        [
          'field' => 'uid.entity.mail',
          'direction' => 'ASC',
        ],
      ],
      'allowed_sorts' => ['title'],
    ]);
  }

  /**
   * Tests that no sorting is allowed when no allowed sorts are given.
   */
  public function testSortWithoutAllowList(): void {
    $this->expectException(UserError::class);
    $this->expectExceptionMessage("Field 'title' is not allowed as sort.");
    $this->executeDataProducer('entity_query', [
      'type' => 'node',
      'sorts' => [
        [
          'field' => 'title',
          'direction' => 'DESC',
        ],
      ],
    ]);
  }

  /**
   * Tests that allowed sorts are applied.
   */
  public function testAllowedSort(): void {
    $result = $this->executeDataProducer('entity_query', [
      'type' => 'node',
      'sorts' => [
        [
          'field' => 'title',
          'direction' => 'DESC',
        ],
      ],
      'allowed_sorts' => ['title'],
    ]);
    $this->assertSame([], $result);
  }

}
