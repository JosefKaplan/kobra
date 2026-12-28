<?php

declare(strict_types=1);

namespace App\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use LogicException;

#[ORM\Entity]
#[ORM\Table(name: 'page_components')]
class PageComponent
{
    use AuditColumns;

    /**
     * Allowed values of $spacingTop/$spacingBottom, in the order the editor's selects offer them:
     * the label shown there and the CSS length that overrides the type's default margin.
     */
    public const SPACING_OPTIONS = [
        'none' => ['label' => 'Žádná',       'css' => '0'],
        'sm'   => ['label' => 'Malá',        'css' => '.75rem'],
        'lg'   => ['label' => 'Velká',       'css' => '4rem'],
        'xl'   => ['label' => 'Extra velká', 'css' => '6rem'],
    ];

    /** Fixed widths a column of a `columns` container can have, in twelfths of the row (value => the editor's label). */
    public const COLUMN_WIDTHS = [
        3 => 'Čtvrtina (25 %)',
        4 => 'Třetina (33 %)',
        6 => 'Polovina (50 %)',
        8 => 'Dvě třetiny (67 %)',
        9 => 'Tři čtvrtiny (75 %)',
    ];
    public const COLUMN_GRID_SIZE = 12;
    /** The least a column without a fixed width gets, in twelfths. */
    public const COLUMN_MIN_COMPUTED = 2;

    /** Container types whose children are listed by descending sortOrder (see isNewestFirst()). */
    public const NEWEST_FIRST_TYPES = ['masonry'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Page::class, inversedBy: 'components')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Page $page;

    /** Container component (e.g. `columns`) this component is nested in; null for top-level components. */
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id', nullable: true, onDelete: 'CASCADE')]
    private ?PageComponent $parent = null;

    /** @var Collection<int, PageComponent> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => 'ASC'])]
    private Collection $children;

    #[ORM\Column(type: 'string', length: 50)]
    private string $type = 'text_block';

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json')]
    private array $content = [];

    #[ORM\Column(name: 'sort_order', type: 'integer', options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(name: 'is_visible', type: 'boolean', options: ['default' => true])]
    private bool $isVisible = true;

    /** Override of the type's built-in top margin; null = use the type default. One of self::SPACING_OPTIONS. */
    #[ORM\Column(name: 'spacing_top', type: 'string', length: 10, nullable: true)]
    private ?string $spacingTop = null;

    /** Override of the type's built-in bottom margin; null = use the type default. One of self::SPACING_OPTIONS. */
    #[ORM\Column(name: 'spacing_bottom', type: 'string', length: 10, nullable: true)]
    private ?string $spacingBottom = null;

    /** Width of this component as a column of its `columns` parent; null = computed from the others. One of self::COLUMN_WIDTHS. */
    #[ORM\Column(name: 'column_width', type: 'smallint', nullable: true)]
    private ?int $columnWidth = null;

    public function __construct()
    {
        $this->children = new ArrayCollection();
        $this->createdDate = new DateTimeImmutable();
    }

    public function getId(): int
    {
        return $this->id ?? throw new LogicException('Page component has no ID until it is persisted.');
    }

    public function getPage(): Page
    {
        return $this->page;
    }

    public function getParent(): ?PageComponent
    {
        return $this->parent;
    }

    public function setParent(?PageComponent $parent): self
    {
        $this->parent = $parent;
        return $this;
    }

    /** @return Collection<int, PageComponent> */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    /**
     * Children in display order — what the app should render, count and reorder.
     * getChildren() stays the raw (ascending) collection for collection management.
     *
     * @return PageComponent[]
     */
    public function getOrderedChildren(): array
    {
        $children = $this->children->getValues();

        return $this->isNewestFirst() ? array_reverse($children) : $children;
    }

    /**
     * Shares of the row its visible columns take: a fixed width is its twelfths, the rest is split evenly among the
     * others. They needn't add up to 12 (a column with a computed width was deleted or hidden, one was added next to
     * a full row) — the row is always filled in their proportion. All are multiplied by the number of computed columns
     * to stay whole numbers: Latte escapes a decimal point in a style attribute, which makes the CSS value invalid.
     *
     * @return array<int, int> child ID => share
     */
    public function getColumnShares(): array
    {
        $columns = array_filter($this->getOrderedChildren(), fn (PageComponent $column): bool => $column->isVisible());
        $fixedWidths = array_filter(array_map(fn (PageComponent $column): ?int => $column->getColumnWidth(), $columns));
        $scale = max(1, count($columns) - count($fixedWidths));
        $computedShare = max(self::COLUMN_MIN_COMPUTED * $scale, self::COLUMN_GRID_SIZE - array_sum($fixedWidths));

        $shares = [];
        foreach ($columns as $column) {
            $width = $column->getColumnWidth();
            $shares[$column->getId()] = $width === null ? $computedShare : $width * $scale;
        }

        return $shares;
    }

    /** Container listing its children newest (highest sortOrder) first — a new child lands on top without renumbering. */
    public function isNewestFirst(): bool
    {
        return in_array($this->type, self::NEWEST_FIRST_TYPES, true);
    }

    public function addChild(PageComponent $child): self
    {
        if (!$this->children->contains($child)) {
            $this->children->add($child);
            $child->setParent($this);
        }
        return $this;
    }


    public function setPage(Page $page): self
    {
        $this->page = $page;
        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    /** @return array<string, mixed> */
    public function getContent(): array
    {
        return $this->content;
    }

    /** @param array<string, mixed> $content */
    public function setContent(array $content): self
    {
        $this->content = $content;
        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;
        return $this;
    }

    public function isVisible(): bool
    {
        return $this->isVisible;
    }

    public function setIsVisible(bool $isVisible): self
    {
        $this->isVisible = $isVisible;
        return $this;
    }

    public function getSpacingTop(): ?string
    {
        return $this->spacingTop;
    }

    public function setSpacingTop(?string $spacingTop): self
    {
        $this->spacingTop = $spacingTop;
        return $this;
    }

    public function getSpacingBottom(): ?string
    {
        return $this->spacingBottom;
    }

    public function setSpacingBottom(?string $spacingBottom): self
    {
        $this->spacingBottom = $spacingBottom;
        return $this;
    }

    public function getColumnWidth(): ?int
    {
        return $this->columnWidth;
    }

    public function setColumnWidth(?int $columnWidth): self
    {
        $this->columnWidth = $columnWidth;
        return $this;
    }
}
