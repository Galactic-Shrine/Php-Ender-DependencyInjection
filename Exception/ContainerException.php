<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\DependencyInjection\Exception;

class ContainerException extends \RuntimeException implements \GalacticShrine\Translation\Contracts\TranslatableExceptionInterface
{
    use \GalacticShrine\Translation\Contracts\PublicException;
}
