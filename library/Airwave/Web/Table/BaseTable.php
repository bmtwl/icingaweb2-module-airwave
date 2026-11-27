<?php

namespace Icinga\Module\Airwave\Web\Table;

use gipfl\IcingaWeb2\Icon;
use gipfl\IcingaWeb2\Link;
use gipfl\IcingaWeb2\Table\ZfQueryBasedTable;
use gipfl\IcingaWeb2\Url;
use Icinga\Module\Airwave\Db;
use InvalidArgumentException;
use ipl\Html\Html;
use Zend_Db_Expr;

/**
 * vspheredb-style list table: gipfl ZfQueryBasedTable gives the standard
 * quick search (?q=), paginator and limiter via renderTo($controller).
 *
 * On top of that:
 * - declarative columns with whitelisted sorting (?sort=alias[ asc|desc])
 * - search() is case-insensitive (ILIKE), escapes % and _, and requires
 *   every whitespace-separated term to match any search column
 *
 * $searchColumns entries are SQL expressions usable in WHERE.
 */
abstract class BaseTable extends ZfQueryBasedTable
{
    /** @var array alias => [title, sort expression|null, default direction] */
    private $awColumns;

    /** @var ?Url */
    private $awSortUrl;

    /** @var array alias => direction */
    private $awSorted = [];

    public function __construct(?Url $sortUrl = null)
    {
        parent::__construct(Db::instance());
        $this->getAttributes()->add('class', 'airwave-table');
        $this->awSortUrl = $sortUrl;
        $this->sortBy($sortUrl === null ? null : $sortUrl->getParam('sort'));
    }

    /** @return array alias => [title, sortExpr|string[]|null, 'ASC'|'DESC'] */
    abstract protected function defineColumns(): array;

    abstract protected function defaultSort(): string;

    protected function sortableColumns(): array
    {
        if ($this->awColumns === null) {
            $this->awColumns = $this->defineColumns();
        }

        return $this->awColumns;
    }

    public function getColumnsToBeRendered()
    {
        return array_map(function ($c) {
            return $c[0];
        }, $this->sortableColumns());
    }

    /** Embedded (non-paginated) use: cap the rows */
    public function limitRows(int $rows): self
    {
        $this->getQuery()->limit($rows);

        return $this;
    }

    public function sortBy(?string $spec): self
    {
        $columns = $this->sortableColumns();
        $spec = trim((string) $spec);
        $alias = $spec;
        $dir = null;
        if (preg_match('/^(\w+)\s+(asc|desc)$/i', $spec, $m)) {
            $alias = $m[1];
            $dir = strtoupper($m[2]);
        }
        if ($alias === '' || empty($columns[$alias][1])) {
            [$alias, $dir] = array_pad(explode(' ', $this->defaultSort()), 2, null);
            if (empty($columns[$alias][1])) {
                throw new InvalidArgumentException("Default sort column $alias is not sortable");
            }
        }
        $dir = $dir ? strtoupper($dir) : $columns[$alias][2];
        $this->awSorted = [$alias => $dir];
        foreach ((array) $columns[$alias][1] as $expr) {
            // Zend would mangle "x ASC NULLS LAST" unless it is an expression
            $this->getQuery()->order(new Zend_Db_Expr("$expr $dir NULLS LAST"));
        }

        return $this;
    }

    public function search($search)
    {
        $search = trim((string) $search);
        if ($search === '' || empty($this->searchColumns)) {
            return $this;
        }
        $db = $this->db();
        foreach (preg_split('/\s+/', $search) as $term) {
            $like = '%' . addcslashes($term, '\\%_') . '%';
            $any = [];
            foreach ($this->searchColumns as $expr) {
                $any[] = $db->quoteInto("CAST($expr AS text) ILIKE ?", $like);
            }
            $this->getQuery()->where('(' . implode(' OR ', $any) . ')');
        }

        return $this;
    }

    protected function renderTitleColumns()
    {
        $tr = $this::tr()->setAttributes(['data-base-target' => '_self']);
        foreach ($this->sortableColumns() as $alias => [$title, $sort, $default]) {
            if ($this->awSortUrl === null || empty($sort)) {
                $tr->add($this::th($title));
                continue;
            }
            $current = $this->awSorted[$alias] ?? null;
            $next = $current === null ? $default : ($current === 'ASC' ? 'DESC' : 'ASC');
            $link = Link::create($title, $this->awSortUrl->without('page')->with('sort', "$alias " . strtolower($next)));
            if ($current !== null) {
                $link->add(Icon::create($current === 'ASC' ? 'up-dir' : 'down-dir'));
            }
            $tr->add($this::th($link));
        }

        return $tr;
    }

    /** "-" placeholder for empty cells */
    protected static function v($value)
    {
        return ($value === null || $value === '') ? '-' : $value;
    }

    protected static function badge(string $class, string $text)
    {
        return Html::tag('span', ['class' => "airwave-badge $class"], $text);
    }
}
