<?php

/*
 * This file is part of dpi/graph-sql-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\Doctrine\Tests;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\Doctrine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Doctrine\SqlAdapterFactory::class)]
final class SqlAdapterFactoryTest extends TestCase
{
    public function testCreate(): void
    {
        $factory = new Doctrine\SqlAdapterFactory();

        foreach (['mysql', 'postgresql', 'postgres', 'pgsql', 'sqlite'] as $scheme) {
            self::assertTrue($factory->supports(new Adapter\Factory\Dsn("{$scheme}://host/graph")), $scheme);
        }
        self::assertFalse($factory->supports(new Adapter\Factory\Dsn('file:///tmp/graph')));
        self::assertInstanceOf(Doctrine\SqlAdapter::class, $factory->create(new Adapter\Factory\Dsn('sqlite:///:memory:')));
    }
}
