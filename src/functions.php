<?php

namespace Symfony\Bridge\PhpSpec;

use Closure;
use Doctrine\ORM\Mapping\ClassMetadata;
use LogicException;

/**
 * The Symfony kernel, container and browser the specs share.
 */
function app(): App
{
    return App::current();
}

/**
 * Runs $seed once for the current describe or context, committed to nothing: each example rolls back to it, and it is
 * rolled back once the describe or context is over. Nested contexts can seed again, on top.
 */
function seed(Closure $seed): void
{
    App::current()->database->seed($seed);
}

/**
 * isolation('reset') for a describe or context that cannot run in one rolled-back transaction: a second connection,
 * an intended commit, DDL. Rows are deleted before each example instead.
 */
function isolation(string $mode): void
{
    App::current()->database->isolation($mode);
}

/**
 * Inserts a row for $class with the fields given, its id among them: rows a spec inserts carry their ids.
 *
 * @param class-string $class
 * @param array<string, mixed> $fields by field or association name
 */
function insert(string $class, array $fields): void
{
    $em = App::current()->em();
    $metadata = $em->getClassMetadata($class);
    $row = [];
    $types = [];

    foreach ($fields as $field => $value) {
        if ($metadata->hasAssociation($field)) {
            $mapping = $metadata->getAssociationMapping($field);
            $column = $mapping['joinColumns'][0]['name'] ?? throw new LogicException(sprintf('%s::$%s owns no join column.', $class, $field));
            $row[$column] = is_object($value) ? current($em->getUnitOfWork()->getEntityIdentifier($value)) : $value;
            continue;
        }
        if (!$metadata->hasField($field)) {
            throw new LogicException(sprintf('%s has no field or association "%s".', $class, $field));
        }
        $row[$metadata->getColumnName($field)] = $value;
        $types[$metadata->getColumnName($field)] = $metadata->getTypeOfField($field);
    }

    $em->getConnection()->insert($metadata->getTableName(), $row, $types);
}

/**
 * The id of the one $class row matching $criteria: read it, never assume it.
 *
 * @param class-string $class
 * @param array<string, mixed> $criteria
 */
function id(string $class, array $criteria): mixed
{
    $em = App::current()->em();
    $entity = $em->getRepository($class)->findOneBy($criteria) ?? throw new LogicException(sprintf('No %s matches %s.', $class, json_encode($criteria)));
    $id = $em->getUnitOfWork()->getEntityIdentifier($entity);

    return count($id) === 1 ? current($id) : $id;
}

/**
 * The $class row inserted last, by id: the one the application just created.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function latest(string $class): object
{
    return ordered($class, 'DESC');
}

/**
 * The $class row inserted first, by id.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function earliest(string $class): object
{
    return ordered($class, 'ASC');
}

/**
 * @internal
 * @template T of object
 * @param class-string<T> $class
 * @return T
 */
function ordered(string $class, string $direction): object
{
    $em = App::current()->em();
    /** @var ClassMetadata<T> $metadata */
    $metadata = $em->getClassMetadata($class);

    return $em->getRepository($class)->findOneBy([], array_fill_keys($metadata->getIdentifierFieldNames(), $direction))
        ?? throw new LogicException(sprintf('There is no %s row.', $class));
}
