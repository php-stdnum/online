<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionClass;
use Stdnum\Contract\NationalVatNumber;
use Stdnum\FI\YtunnusFormat;
use Stdnum\Global\IsniFormat;
use Stdnum\Global\IssnFormat;
use Stdnum\Registry\Registry;

/** Inspect runtime source using the public API of the installed core distribution. */
final class Boundary
{
    private Parser $parser;

    /** @var array<string, true> */
    private array $public;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->public = array_fill_keys([
            ...array_column(Registry::all(), 'class'),
            Registry::class,
            NationalVatNumber::class,
            YtunnusFormat::class,
            IsniFormat::class,
            IssnFormat::class,
        ], true);
    }

    /** @return list<string> */
    public function violations(string $source): array
    {
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($source) ?? []);
        $issues = [];
        foreach ((new NodeFinder())->find($nodes, fn (Node $node) => $this->forbidden($node)) as $node) {
            $issues[] = 'Line '.$node->getStartLine().' uses an unsupported dependency or indirect access ('.$node->getType().').';
        }
        return $issues;
    }

    private function forbidden(Node $node): bool
    {
        if ($node instanceof Name) {
            return $this->forbiddenName($node->toString());
        }
        if ($node instanceof Scalar\String_) {
            $text = str_replace('\\', '/', $node->value);
            return preg_match('~(?:^|/)(?:resources|tests?|fixtures?|bin|scripts?|build|vendor)(?:/|$)|(?:^|/)Stdnum/|^Reflection~i', $text) === 1;
        }
        if ($node instanceof Scalar\MagicConst\Dir || $node instanceof Scalar\MagicConst\File) {
            return true;
        }
        if ($node instanceof Expr\StaticCall) {
            if (! $node->class instanceof Name || ! $node->name instanceof Node\Identifier) {
                return true;
            }
            $class = $node->class->toString();
            $method = $node->name->toString();
            return ($class === Registry::class && $method !== 'resolve')
                || ($class === 'Closure' && strtolower($method) === 'bind')
                || (isset($this->public[$class]) && ! in_array($method, ['resolve', 'tryParse'], true));
        }
        if ($node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall) {
            return ! $node->name instanceof Node\Identifier || strtolower($node->name->toString()) === 'bindto';
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            return in_array(strtolower($node->name->getLast()), [
                'class_alias', 'call_user_func', 'call_user_func_array', 'file_get_contents', 'readfile', 'unserialize',
            ], true);
        }
        return $node instanceof Expr\Include_ || $node instanceof Expr\Eval_
            || ($node instanceof Expr\New_ && $node->class instanceof Expr);
    }

    private function forbiddenName(string $name): bool
    {
        if (str_starts_with($name, 'Stdnum\\Online\\') || $name === 'Stdnum\\Online'
            || str_starts_with($name, 'Psr\\Http\\') || $name === 'Psr\\SimpleCache\\CacheInterface') {
            return false;
        }
        if (isset($this->public[$name]) && (class_exists($name) || interface_exists($name))) {
            return str_contains((string) (new ReflectionClass($name))->getDocComment(), '@internal');
        }
        // Unqualified names include PHP built-ins and namespace-relative function calls.
        return str_contains($name, '\\') || str_starts_with(strtolower($name), 'reflection');
    }
}
