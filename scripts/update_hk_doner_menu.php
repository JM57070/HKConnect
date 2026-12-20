<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

function ensureCategory(PDO $pdo, int $restaurantId, string $name, int $sortOrder, array $aliases = []): int
{
    $find = $pdo->prepare('SELECT id FROM categories WHERE restaurant_id = :restaurant_id AND name = :name LIMIT 1');
    $find->execute(['restaurant_id' => $restaurantId, 'name' => $name]);
    $id = $find->fetchColumn();

    if ($id === false) {
        foreach ($aliases as $alias) {
            $find->execute(['restaurant_id' => $restaurantId, 'name' => $alias]);
            $id = $find->fetchColumn();
            if ($id !== false) {
                $pdo->prepare('UPDATE categories SET name = :name, sort_order = :sort_order WHERE id = :id')
                    ->execute(['name' => $name, 'sort_order' => $sortOrder, 'id' => $id]);
                return (int) $id;
            }
        }

        $pdo->prepare('INSERT INTO categories (restaurant_id, name, sort_order) VALUES (:restaurant_id, :name, :sort_order)')
            ->execute(['restaurant_id' => $restaurantId, 'name' => $name, 'sort_order' => $sortOrder]);
        return (int) $pdo->lastInsertId();
    }

    $pdo->prepare('UPDATE categories SET sort_order = :sort_order WHERE id = :id')
        ->execute(['sort_order' => $sortOrder, 'id' => $id]);
    return (int) $id;
}

function upsertProduct(PDO $pdo, int $restaurantId, array $spec): int
{
    $find = $pdo->prepare('SELECT id FROM products WHERE restaurant_id = :restaurant_id AND name = :name LIMIT 1');
    $find->execute(['restaurant_id' => $restaurantId, 'name' => $spec['name']]);
    $id = $find->fetchColumn();

    if ($id === false) {
        foreach ($spec['aliases'] ?? [] as $alias) {
            $find->execute(['restaurant_id' => $restaurantId, 'name' => $alias]);
            $id = $find->fetchColumn();
            if ($id !== false) {
                break;
            }
        }
    }

    $values = [
        'restaurant_id' => $restaurantId,
        'category_id' => $spec['category_id'],
        'name' => $spec['name'],
        'description' => $spec['description'],
        'price_cents' => $spec['price_cents'],
        'badge' => $spec['badge'] ?? 'NONE',
        'sort_order' => $spec['sort_order'],
    ];

    if ($id === false) {
        $pdo->prepare('
            INSERT INTO products (restaurant_id, category_id, name, description, price_cents, badge, sort_order)
            VALUES (:restaurant_id, :category_id, :name, :description, :price_cents, :badge, :sort_order)
        ')->execute($values);
        $id = $pdo->lastInsertId();
    } else {
        $values['id'] = $id;
        $pdo->prepare('
            UPDATE products
            SET category_id = :category_id,
                name = :name,
                description = :description,
                price_cents = :price_cents,
                badge = :badge,
                is_available = 1,
                sort_order = :sort_order
            WHERE id = :id AND restaurant_id = :restaurant_id
        ')->execute($values);
    }

    return (int) $id;
}

function replaceOptionGroups(PDO $pdo, int $productId, array $groups): void
{
    $findGroups = $pdo->prepare('SELECT id FROM option_groups WHERE product_id = :product_id');
    $findGroups->execute(['product_id' => $productId]);
    $groupIds = array_map('intval', $findGroups->fetchAll(PDO::FETCH_COLUMN));

    if ($groupIds !== []) {
        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $pdo->prepare("DELETE FROM option_items WHERE option_group_id IN ({$placeholders})")->execute($groupIds);
        $pdo->prepare('DELETE FROM option_groups WHERE product_id = :product_id')->execute(['product_id' => $productId]);
    }

    foreach ($groups as $sortOrder => $group) {
        $pdo->prepare('
            INSERT INTO option_groups (product_id, name, min_select, max_select, is_required, sort_order)
            VALUES (:product_id, :name, :min_select, :max_select, :is_required, :sort_order)
        ')->execute([
            'product_id' => $productId,
            'name' => $group['name'],
            'min_select' => $group['min_select'],
            'max_select' => $group['max_select'],
            'is_required' => $group['is_required'] ? 1 : 0,
            'sort_order' => $sortOrder + 1,
        ]);
        $groupId = (int) $pdo->lastInsertId();
        $insertOption = $pdo->prepare('
            INSERT INTO option_items (option_group_id, name, price_delta_cents)
            VALUES (:group_id, :name, :price_delta_cents)
        ');

        foreach ($group['items'] as [$name, $priceDelta]) {
            $insertOption->execute([
                'group_id' => $groupId,
                'name' => $name,
                'price_delta_cents' => $priceDelta,
            ]);
        }
    }
}

try {
    $pdo->beginTransaction();

    $restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE slug = :slug LIMIT 1');
    $restaurantQuery->execute(['slug' => 'hk-doner']);
    $restaurantId = $restaurantQuery->fetchColumn();
    if ($restaurantId === false) {
        throw new RuntimeException('Restaurant hk-doner introuvable.');
    }
    $restaurantId = (int) $restaurantId;

    $categoryIds = [
        'Sandwichs' => ensureCategory($pdo, $restaurantId, 'Sandwichs', 1, ['Sandwiches']),
        'Snacks' => ensureCategory($pdo, $restaurantId, 'Snacks', 2, ['Tex-Mex']),
        'Barquettes' => ensureCategory($pdo, $restaurantId, 'Barquettes', 3),
        'Assiettes' => ensureCategory($pdo, $restaurantId, 'Assiettes', 4),
        'Durum' => ensureCategory($pdo, $restaurantId, 'Durum', 5, ['Durums']),
        'Menu Enfants' => ensureCategory($pdo, $restaurantId, 'Menu Enfants', 6),
        'Desserts' => ensureCategory($pdo, $restaurantId, 'Desserts', 7),
        'Boissons' => ensureCategory($pdo, $restaurantId, 'Boissons', 8),
    ];

    $formatOptions = static function (string $simplePrice, string $doublePrice): array {
        return [
            [
                'name' => 'Format',
                'min_select' => 1,
                'max_select' => 1,
                'is_required' => true,
                'items' => [['Simple', 0], ['Double', (int) $doublePrice - (int) $simplePrice]],
            ],
        ];
    };

    $menuAddOn = [
        'name' => 'Menu frites + boisson',
        'min_select' => 0,
        'max_select' => 1,
        'is_required' => false,
        'items' => [['Frites + boisson', 350]],
    ];
    $friesAddOn = [
        'name' => 'Supplément frites',
        'min_select' => 0,
        'max_select' => 1,
        'is_required' => false,
        'items' => [['Frites', 150]],
    ];
    $extras = [
        'name' => 'Suppléments',
        'min_select' => 0,
        'max_select' => 4,
        'is_required' => false,
        'items' => [['Fromage', 100], ['Œuf', 100], ['Sauce', 50], ['Oignons cuits', 100]],
    ];
    $sandwichGroups = static function (?array $format = null) use ($menuAddOn, $friesAddOn, $extras): array {
        return array_merge($format ?? [], [$menuAddOn, $friesAddOn, $extras]);
    };
    $quantityGroup = static function (array $quantities): array {
        $base = $quantities[0][1];
        return [[
            'name' => 'Quantité',
            'min_select' => 1,
            'max_select' => 1,
            'is_required' => true,
            'items' => array_map(static fn(array $item): array => [$item[0], $item[1] - $base], $quantities),
        ]];
    };
    $sizeGroup = static function (int $largeDelta): array {
        return [[
            'name' => 'Taille',
            'min_select' => 1,
            'max_select' => 1,
            'is_required' => true,
            'items' => [['Petite', 0], ['Grande', $largeDelta]],
        ]];
    };

    $products = [
        [
            'name' => 'Durum Kebab',
            'aliases' => ['Durum Kebab Spécial'],
            'category_id' => $categoryIds['Durum'],
            'description' => 'Notre durum phare. Sauce au choix, frites en supplément.',
            'price_cents' => 700,
            'badge' => 'BEST_SELLER',
            'sort_order' => 1,
            'groups' => [
                [
                    'name' => 'Viande',
                    'min_select' => 1,
                    'max_select' => 1,
                    'is_required' => true,
                    'items' => [['Poulet grillé', 0], ['Kebab veau-dinde', 0], ['Kefta maison', 0], ['Mixte (kebab + poulet)', 0]],
                ],
                [
                    'name' => 'Sauce au choix',
                    'min_select' => 0,
                    'max_select' => 1,
                    'is_required' => false,
                    'items' => [['Blanche', 0], ['Algérienne', 0], ['Barbecue', 0]],
                ],
                $friesAddOn,
                $extras,
            ],
        ],
        [
            'name' => 'Kebab',
            'aliases' => ['Sandwich Kebab'],
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Sandwich kebab, disponible en simple ou double.',
            'price_cents' => 700,
            'sort_order' => 1,
            'groups' => $sandwichGroups($formatOptions('700', '1100')),
        ],
        [
            'name' => 'Hamburger',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Hamburger, disponible en simple ou double.',
            'price_cents' => 600,
            'sort_order' => 2,
            'groups' => $sandwichGroups($formatOptions('600', '800')),
        ],
        [
            'name' => 'Cheese burger',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Cheese burger, disponible en simple ou double.',
            'price_cents' => 650,
            'sort_order' => 3,
            'groups' => $sandwichGroups($formatOptions('650', '900')),
        ],
        [
            'name' => 'Végétarien',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Sandwich végétarien.',
            'price_cents' => 650,
            'sort_order' => 4,
            'groups' => $sandwichGroups(),
        ],
        [
            'name' => 'Saucisse turque',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Sandwich à la saucisse turque.',
            'price_cents' => 650,
            'sort_order' => 5,
            'groups' => $sandwichGroups(),
        ],
        [
            'name' => 'Brochette poulet (fait maison)',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Brochette de poulet faite maison.',
            'price_cents' => 800,
            'sort_order' => 6,
            'groups' => $sandwichGroups(),
        ],
        [
            'name' => 'Kofte',
            'category_id' => $categoryIds['Sandwichs'],
            'description' => 'Sandwich kofte.',
            'price_cents' => 750,
            'sort_order' => 7,
            'groups' => $sandwichGroups(),
        ],
        [
            'name' => 'Nuggets',
            'category_id' => $categoryIds['Snacks'],
            'description' => 'Nuggets de poulet.',
            'price_cents' => 550,
            'sort_order' => 1,
            'groups' => $quantityGroup([['x6', 550], ['x9', 750], ['x12', 950]]),
        ],
        [
            'name' => 'Tenders Maison',
            'aliases' => ['Tenders Maison x5'],
            'category_id' => $categoryIds['Snacks'],
            'description' => 'Tenders faits maison.',
            'price_cents' => 600,
            'sort_order' => 2,
            'groups' => $quantityGroup([['x4', 600], ['x6', 800], ['x9', 1000], ['x12', 1400]]),
        ],
        [
            'name' => 'Croquettes de fromage',
            'category_id' => $categoryIds['Snacks'],
            'description' => 'Croquettes de fromage.',
            'price_cents' => 600,
            'sort_order' => 3,
            'groups' => $quantityGroup([['x6', 600], ['x9', 750], ['x12', 1000]]),
        ],
        [
            'name' => 'Bâtonnets de mozzarella',
            'category_id' => $categoryIds['Snacks'],
            'description' => 'Bâtonnets de mozzarella panés.',
            'price_cents' => 600,
            'sort_order' => 4,
            'groups' => $quantityGroup([['x6', 600], ['x9', 750], ['x12', 1000]]),
        ],
        [
            'name' => 'Onion rings',
            'category_id' => $categoryIds['Snacks'],
            'description' => 'Rondelles d’oignon panées.',
            'price_cents' => 600,
            'sort_order' => 5,
            'groups' => $quantityGroup([['x6', 600], ['x9', 750], ['x12', 1050]]),
        ],
        [
            'name' => 'Barquette kebab',
            'category_id' => $categoryIds['Barquettes'],
            'description' => 'Kebab en barquette.',
            'price_cents' => 550,
            'sort_order' => 1,
            'groups' => $sizeGroup(200),
        ],
        [
            'name' => 'Barquette frites',
            'category_id' => $categoryIds['Barquettes'],
            'description' => 'Frites en barquette.',
            'price_cents' => 350,
            'sort_order' => 2,
            'groups' => $sizeGroup(100),
        ],
        [
            'name' => 'Box viande + kebab',
            'category_id' => $categoryIds['Barquettes'],
            'description' => 'Box viande et kebab.',
            'price_cents' => 800,
            'sort_order' => 3,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Hamburger',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette hamburger.',
            'price_cents' => 1150,
            'sort_order' => 1,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Kebab',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette kebab.',
            'price_cents' => 1300,
            'sort_order' => 2,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Cheese burger',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette cheese burger.',
            'price_cents' => 1250,
            'sort_order' => 3,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Kofte',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette kofte.',
            'price_cents' => 1350,
            'sort_order' => 4,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Saucisse turque',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette saucisse turque.',
            'price_cents' => 1250,
            'sort_order' => 5,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Mixte',
            'aliases' => ['Assiette Mixte Royale'],
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette mixte.',
            'price_cents' => 1650,
            'sort_order' => 6,
            'groups' => [],
        ],
        [
            'name' => 'Assiette Poulet (fait maison)',
            'category_id' => $categoryIds['Assiettes'],
            'description' => 'Assiette poulet faite maison.',
            'price_cents' => 1350,
            'sort_order' => 7,
            'groups' => [],
        ],
        [
            'name' => 'Menu enfant',
            'aliases' => ['Menu Kid Burger'],
            'category_id' => $categoryIds['Menu Enfants'],
            'description' => 'Kebab, nuggets ou tenders au choix, frites, boisson et surprise incluses.',
            'price_cents' => 700,
            'badge' => 'FORMULE',
            'sort_order' => 1,
            'groups' => [[
                'name' => 'Plat au choix',
                'min_select' => 1,
                'max_select' => 1,
                'is_required' => true,
                'items' => [['Kebab', 0], ['Nuggets', 0], ['Tenders', 0]],
            ]],
        ],
        [
            'name' => 'Tiramisu',
            'category_id' => $categoryIds['Desserts'],
            'description' => 'Tiramisu au parfum de votre choix.',
            'price_cents' => 350,
            'sort_order' => 1,
            'groups' => [[
                'name' => 'Parfum',
                'min_select' => 1,
                'max_select' => 1,
                'is_required' => true,
                'items' => [['Spéculos', 0], ['Nutella', 0], ['Cookies', 0], ['Oréo', 0], ['Oréo blanc', 0]],
            ]],
        ],
    ];

    foreach ($products as $spec) {
        $productId = upsertProduct($pdo, $restaurantId, $spec);
        replaceOptionGroups($pdo, $productId, $spec['groups']);
    }

    $pdo->prepare('
        UPDATE products
        SET is_available = 0
        WHERE restaurant_id = :restaurant_id AND name = :name
    ')->execute(['restaurant_id' => $restaurantId, 'name' => 'Sandwich Tacos Double']);

    $pdo->commit();
    echo sprintf("Menu HK Doner mis à jour (%d produits configurés).\n", count($products));
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Échec de la mise à jour du menu : ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
