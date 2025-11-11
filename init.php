<?php

/**
 * Скрипт автоматического распределения товаров по корзинам в зависимости от складов
 * 
 * При добавлении товара в корзину система проверяет:
 * 1. Наличие товара на текущем складе (мультикорзина)
 * 2. Если товара нет, проверяет стандартный склад из свойства товара
 * 3. Если товар найден на стандартном складе - переключает корзину на этот склад
 * 4. Если товара нет нигде - выводит ошибку
 */

// Подключение необходимых классов Bitrix D7
use Bitrix\Main\Loader;                    // Загрузчик модулей
use Bitrix\Main\EventManager;              // Менеджер событий
use Bitrix\Main\Context;                    // Контекст запроса
use Bitrix\Main\Event;                     // Класс события
use Bitrix\Main\Entity\ReferenceField;     // Связь таблиц через ORM
use Bitrix\Main\EventResult;                // Результат обработки события
use Bitrix\Sale\BasketItem;                 // Элемент корзины
use Bitrix\Sale\Fuser;                      // Пользователь корзины (fuser)
use Bitrix\Sale\ResultError;                // Ошибка результата
use Bitrix\Iblock\PropertyTable;           // Таблица свойств инфоблока
use Bitrix\Iblock\ElementPropertyTable;    // Таблица значений свойств элементов
use Bitrix\Catalog\StoreProductTable;      // Таблица остатков товаров на складах
use Bitrix\Catalog\CatalogIblockTable;     // Таблица связи каталога и инфоблоков
use Bitrix\Iblock\IblockTable;             // Таблица инфоблоков
use Sotbit\Multibasket\Entity\MBasketItemPropsTable;  // Таблица свойств элементов мультикорзины
use Sotbit\Multibasket\Entity\MBasketTable;          // Таблица мультикорзин
use Sotbit\Multibasket\Entity\MBasketItemTable;         // Таблица элементов мультикорзины
use Sotbit\Multibasket\Models\MBasket;                // Модель мультикорзины
use Sotbit\Multibasket\Helpers\Config;                // Конфигурация модуля мультикорзины
use Sotbit\Multibasket\Models\MBasketCollection;     // Коллекция мультикорзин

/**
 * Класс для создания свойства "Стандартный склад" в инфоблоке каталога
 * 
 * Это свойство хранит ID склада, который является стандартным для товара.
 * Если товара нет на текущем складе, система проверит этот склад.
 */
class SotbitCustomPropertyCreator
{
    /**
     * Создает свойство "Стандартный склад" в инфоблоке каталога, если его еще нет
     * 
     * @return bool true - если свойство создано или уже существует, false - если ошибка
     */
    public static function createStandardWarehouseProperty(): bool
    {
        // Проверяем, подключен ли модуль инфоблоков
        if (!Loader::includeModule('iblock')) {
            return false;
        }

        // Получаем ID инфоблока каталога
        $catalogIblockId = self::getCatalogIblockId();
        if (!$catalogIblockId) {
            return false;
        }

        // Проверяем, существует ли уже свойство с кодом STANDARD_WAREHOUSE
        $existingProperty = PropertyTable::getList([
            'filter' => [
                '=IBLOCK_ID' => $catalogIblockId,      // В нужном инфоблоке
                '=CODE' => 'STANDARD_WAREHOUSE',      // С нужным кодом
            ],
            'select' => ['ID'],                        // Выбираем только ID
        ])->fetch();

        // Если свойство уже существует - возвращаем успех
        if ($existingProperty) {
            return true;
        }

        // Создаем новое свойство
        $result = PropertyTable::add([
            'IBLOCK_ID' => $catalogIblockId,          // ID инфоблока каталога
            'NAME' => 'Стандартный склад',            // Название свойства
            'CODE' => 'STANDARD_WAREHOUSE',            // Символьный код свойства
            'PROPERTY_TYPE' => 'N',                    // Тип: N - число (хранит ID склада)
            'MULTIPLE' => 'N',                         // Множественное: N - нет (один склад)
            'IS_REQUIRED' => 'N',                      // Обязательное: N - нет
            'SORT' => 100,                             // Сортировка в админке
            'ACTIVE' => 'Y',                           // Активное: Y - да
        ]);

        return $result->isSuccess();
    }

    /**
     * Получает ID инфоблока каталога
     * 
     * Сначала пытается получить через модуль Catalog (надежнее),
     * если не получается - ищет инфоблок с типом 'catalog'
     * 
     * @return int|false ID инфоблока или false, если не найден
     */
    private static function getCatalogIblockId()
    {
        // Пытаемся получить через модуль Catalog
        if (Loader::includeModule('catalog')) {
            $catalog = CatalogIblockTable::getList([
                'select' => ['IBLOCK_ID'],             // Выбираем ID инфоблока
                'order' => ['IBLOCK_ID' => 'ASC'],     // Сортируем по возрастанию
                'limit' => 1,                          // Берем первый
            ])->fetch();

            // Если нашли - возвращаем ID
            if ($catalog && isset($catalog['IBLOCK_ID'])) {
                return (int)$catalog['IBLOCK_ID'];
            }
        }

        // Запасной вариант: ищем инфоблок с типом 'catalog'
        $iblock = IblockTable::getList([
            'filter' => [
                '=IBLOCK_TYPE_ID' => 'catalog',       // Тип инфоблока - каталог
            ],
            'select' => ['ID'],
            'order' => ['ID' => 'ASC'],
            'limit' => 1,
        ])->fetch();

        return $iblock ? (int)$iblock['ID'] : false;
    }
}

/**
 * Интерфейс для обработчиков проверки склада
 * 
 * Реализует паттерн Chain of Responsibility (Цепочка обязанностей).
 * Каждый обработчик проверяет свой склад и передает управление следующему,
 * если товара нет на его складе.
 */
interface SotbitCustomStoreCheckHandler
{
    /**
     * Устанавливает следующий обработчик в цепочке
     * 
     * @param SotbitCustomStoreCheckHandler $handler Следующий обработчик
     * @return SotbitCustomStoreCheckHandler Возвращает обработчик для цепочки вызовов
     */
    public function setNext(SotbitCustomStoreCheckHandler $handler): SotbitCustomStoreCheckHandler;

    /**
     * Обрабатывает проверку наличия товара на складе
     * 
     * @param int $productId ID товара
     * @param BasketItem $basketItem Элемент корзины
     * @return EventResult|null null - если товар найден, EventResult с ошибкой - если нет
     */
    public function handle(int $productId, BasketItem $basketItem): ?EventResult;
}

/**
 * Репозиторий для работы со складами и остатками товаров
 * 
 * Содержит методы для получения информации о складах,
 * остатках товаров и создания мультикорзин.
 */
class SotbitCustomStoreRepository
{
    /**
     * Кеш остатков товаров на складах
     * Структура: [productId][storeId] => amount
     * Используется для оптимизации - не делать лишние запросы к БД
     */
    public static $amountCache = [];

    /**
     * Определяет, на какой склад нужно добавить товар
     * 
     * Запускает цепочку обработчиков проверки складов:
     * 1. Текущий склад мультикорзины
     * 2. Стандартный склад товара
     * 3. Ошибка (если товара нет нигде)
     * 
     * @param BasketItem $basketItem Элемент корзины, который добавляется
     * @return EventResult|null null - если товар можно добавить, EventResult - если ошибка
     */
    public static function resolveBasketItemStore(BasketItem $basketItem): ?EventResult
    {
        // Проверяем, можно ли вообще купить этот товар
        if (!$basketItem->canBuy()) {
            return null;
        }

        // Получаем ID товара
        $productId = (int)$basketItem->getField('PRODUCT_ID');
        if (!$productId) {
            return null;
        }

        // Создаем цепочку обработчиков
        // Порядок важен: сначала текущий склад, потом стандартный, потом ошибка
        $chain = new SotbitCustomCurrentStoreHandler();
        $chain->setNext(new SotbitCustomStandardStoreHandler())
            ->setNext(new SotbitCustomOutOfStockHandler());

        // Запускаем цепочку проверок
        return $chain->handle($productId, $basketItem);
    }

    /**
     * Получает ID склада текущей активной корзины пользователя
     * 
     * @return int ID склада
     */
    public static function getCurrentBasketStoreId(): int
    {
        // Получаем текущую мультикорзину
        $mBasket = self::createMBasket();
        // Возвращаем ID склада этой корзины
        return (int)$mBasket->getStoreId();
    }

    /**
     * Получает остаток товара на указанном складе
     * 
     * Использует кеширование для оптимизации - если остаток уже запрашивался,
     * возвращает из кеша, иначе делает запрос к БД.
     * 
     * @param int $productId ID товара
     * @param int $storeId ID склада
     * @return float|int Остаток товара на складе (0, если товара нет)
     */
    public static function getStoreAmount(int $productId, int $storeId): float|int
    {
        // Проверяем кеш
        if (isset(self::$amountCache[$productId][$storeId])) {
            return self::$amountCache[$productId][$storeId];
        }

        // Запрашиваем остаток из БД через ORM
        $storeProduct = StoreProductTable::getList([
            'filter' => [
                '=PRODUCT_ID' => $productId,          // ID товара
                '=STORE_ID'   => $storeId,             // ID склада
            ],
            'select' => ['AMOUNT']                      // Выбираем только остаток
        ])->fetch();

        // Если запись найдена - берем остаток, иначе 0
        $amount = $storeProduct !== false ? (float)$storeProduct['AMOUNT'] : 0;
        
        // Сохраняем в кеш
        self::$amountCache[$productId][$storeId] = $amount;

        return $amount;
    }

    /**
     * Получает ID стандартного склада для товара из его свойства
     * 
     * Читает значение свойства STANDARD_WAREHOUSE у товара.
     * Это свойство содержит ID склада, который является стандартным для данного товара.
     * 
     * @param int $productId ID товара (элемента инфоблока)
     * @return int|false ID склада или false, если свойство не заполнено
     */
    public static function getStandardStoreByProductId(int $productId): int|false
    {
        // Запрашиваем значение свойства через ORM с JOIN к таблице свойств
        $property = ElementPropertyTable::getList([
            'select' => ['VALUE'],                      // Выбираем значение свойства
            'filter' => [
                '=IBLOCK_ELEMENT_ID' => $productId,    // Для нужного товара
                'PROPERTY.CODE' => 'STANDARD_WAREHOUSE', // С нужным кодом свойства
            ],
            'runtime' => [
                // Создаем связь с таблицей свойств через ReferenceField
                new ReferenceField(
                    'PROPERTY',                        // Алиас связи
                    PropertyTable::class,              // Таблица, к которой связываемся
                    ['=this.IBLOCK_PROPERTY_ID' => 'ref.ID'] // Условие связи
                )
            ]
        ])->fetch();

        // Если свойство найдено и имеет значение - возвращаем ID склада
        return ($property && $property['VALUE']) ? (int)$property['VALUE'] : false;
    }

    /**
     * Создает или получает текущую мультикорзину пользователя
     * 
     * @return MBasket Объект мультикорзины
     */
    public static function createMBasket(): MBasket
    {
        // Создаем объект пользователя корзины (fuser)
        $fuser = new Fuser;
        
        // Получаем текущую мультикорзину через метод модуля
        return MBasket::getCurrent(
            $fuser,                                    // Пользователь корзины
            new MBasketTable,                          // Таблица корзин
            new MBasketItemTable,                      // Таблица элементов корзин
            new MBasketItemPropsTable,                 // Таблица свойств элементов
            Context::getCurrent()                      // Текущий контекст (сайт, язык и т.д.)
        );
    }
}

/**
 * Обработчик проверки текущего склада мультикорзины
 * 
 * Это первый обработчик в цепочке. Проверяет наличие товара
 * на складе, который связан с текущей активной корзиной пользователя.
 */
class SotbitCustomCurrentStoreHandler implements SotbitCustomStoreCheckHandler
{
    /**
     * Следующий обработчик в цепочке
     */
    private ?SotbitCustomStoreCheckHandler $next = null;

    /**
     * Устанавливает следующий обработчик
     */
    public function setNext(SotbitCustomStoreCheckHandler $handler): SotbitCustomStoreCheckHandler
    {
        $this->next = $handler;
        return $handler;
    }

    /**
     * Проверяет наличие товара на текущем складе
     * 
     * Если товар есть (остаток > 0) - возвращает null (товар можно добавить).
     * Если товара нет (остаток = 0) - передает управление следующему обработчику.
     * 
     * @param int $productId ID товара
     * @param BasketItem $basketItem Элемент корзины
     * @return EventResult|null null - если товар найден, иначе передает следующему
     */
    public function handle(int $productId, BasketItem $basketItem): ?EventResult
    {
        // Получаем ID склада текущей корзины
        $storeId = SotbitCustomStoreRepository::getCurrentBasketStoreId();
        
        // Получаем остаток товара на этом складе
        $amount = SotbitCustomStoreRepository::getStoreAmount($productId, $storeId);

        // Если товар есть на текущем складе - разрешаем добавление
        if ($amount > 0) {
            return null;  // null означает успех - товар можно добавить
        }

        // Если товара нет - передаем управление следующему обработчику
        return $this->next?->handle($productId, $basketItem);
    }
}

/**
 * Обработчик проверки стандартного склада товара
 * 
 * Это второй обработчик в цепочке. Проверяет наличие товара
 * на стандартном складе, который указан в свойстве товара STANDARD_WAREHOUSE.
 */
class SotbitCustomStandardStoreHandler implements SotbitCustomStoreCheckHandler
{
    /**
     * Следующий обработчик в цепочке
     */
    private ?SotbitCustomStoreCheckHandler $next = null;

    /**
     * Устанавливает следующий обработчик
     */
    public function setNext(SotbitCustomStoreCheckHandler $handler): SotbitCustomStoreCheckHandler
    {
        $this->next = $handler;
        return $handler;
    }

    /**
     * Проверяет наличие товара на стандартном складе
     * 
     * Если стандартный склад не указан - считаем остаток = 0 и передаем дальше.
     * Если склад указан и товар есть - переключаем корзину на этот склад.
     * Если склад указан, но товара нет - передаем дальше.
     * 
     * @param int $productId ID товара
     * @param BasketItem $basketItem Элемент корзины
     * @return EventResult|null null - если товар найден, иначе передает следующему
     */
    public function handle(int $productId, BasketItem $basketItem): ?EventResult
    {
        // Получаем ID стандартного склада из свойства товара
        $standardStoreId = SotbitCustomStoreRepository::getStandardStoreByProductId($productId);

        // Если стандартный склад не указан - считаем остаток = 0
        // Передаем управление следующему обработчику (который вернет ошибку)
        if (!$standardStoreId) {
            return $this->next?->handle($productId, $basketItem);
        }

        // Получаем остаток товара на стандартном складе
        $amount = SotbitCustomStoreRepository::getStoreAmount($productId, $standardStoreId);
        
        // Если товар есть на стандартном складе
        if ($amount > 0) {
            // Переключаем текущую корзину пользователя на этот склад
            SotbitCustomBasketRepository::changeCurrentBasketByStoreId($standardStoreId);
            // Разрешаем добавление товара
            return null;
        }

        // Если товара нет на стандартном складе - передаем управление следующему
        return $this->next?->handle($productId, $basketItem);
    }
}

/**
 * Обработчик ошибки "товар отсутствует на складе"
 * 
 * Это последний обработчик в цепочке. Вызывается только если товар
 * не найден ни на текущем складе, ни на стандартном.
 */
class SotbitCustomOutOfStockHandler implements SotbitCustomStoreCheckHandler
{
    /**
     * Устанавливает следующий обработчик (в данном случае не используется)
     */
    public function setNext(SotbitCustomStoreCheckHandler $handler): SotbitCustomStoreCheckHandler
    {
        return $handler;
    }

    /**
     * Возвращает ошибку о том, что товар отсутствует на складе
     * 
     * Этот метод вызывается только если товар не найден ни на одном складе.
     * 
     * @param int $productId ID товара
     * @param BasketItem $basketItem Элемент корзины
     * @return EventResult Всегда возвращает ошибку
     */
    public function handle(int $productId, BasketItem $basketItem): ?EventResult
    {
        // Возвращаем ошибку - товар нельзя добавить в корзину
        return new EventResult(
            EventResult::ERROR,                        // Тип результата - ошибка
            new ResultError('Товар отсутствует на складе') // Текст ошибки
        );
    }
}

/**
 * Репозиторий для работы с корзиной
 * 
 * Содержит обработчик события добавления товара в корзину
 * и метод для переключения корзины на другой склад.
 */
class SotbitCustomBasketRepository
{
    /**
     * Обработчик события OnSaleBasketItemRefreshData
     * 
     * Это событие срабатывает при добавлении товара в корзину.
     * Метод проверяет наличие товара на складах и решает,
     * можно ли добавить товар в корзину.
     * 
     * @param Event $event Событие добавления товара в корзину
     * @return EventResult|null Результат проверки (null - успех, EventResult - ошибка)
     */
    public static function checkAddedItems(Event $event)
    {
        // Получаем текущий контекст (сайт, язык и т.д.)
        $context = Context::getCurrent();

        // Проверяем, включен ли модуль мультикорзины для этого сайта
        if (!Config::moduleIsEnabled($context->getSite())) {
            return;  // Если модуль выключен - не обрабатываем
        }

        // Проверяем режим работы модуля
        // Если режим 'default' - используем стандартную логику, наша не нужна
        if (Config::getWorkMode($context->getSite()) === 'default') {
            return;
        }

        // Проверяем, нужно ли игнорировать это событие
        // (например, если товар добавляется программно, а не пользователем)
        if (MBasketCollection::ignorEvent()) {
            return;
        }

        // Получаем элемент корзины из события
        /** @var BasketItem */
        $basketItem = $event->getParameter('ENTITY');

        // Игнорируем служебные товары (например, оплата с внутреннего счета)
        if ($basketItem->getProvider() === '\Bitrix\Sale\ProviderAccountPay') {
            return;
        }

        // Проверяем, что у товара есть ID
        if (!$basketItem->getField('PRODUCT_ID')) {
            return;
        }

        // Запускаем проверку складов через репозиторий
        // Метод вернет null, если товар можно добавить, или EventResult с ошибкой
        return SotbitCustomStoreRepository::resolveBasketItemStore($basketItem);
    }

    /**
     * Переключает текущую корзину пользователя на указанный склад
     * 
     * Снимает флаг CURRENT_BASKET со всех корзин пользователя,
     * затем устанавливает его для корзины указанного склада.
     * 
     * @param int $storeId ID склада, на который нужно переключиться
     * @return bool true - если успешно, false - если ошибка
     */
    public static function changeCurrentBasketByStoreId(int $storeId): bool
    {
        // Получаем ID пользователя корзины (fuser)
        $fuserId = Fuser::getId();

        // Находим все корзины пользователя, которые помечены как текущие
        $baskets = MBasketTable::getList([
            'select' => ['ID'],
            'filter' => [
                '=FUSER_ID' => $fuserId,              // Корзины этого пользователя
                '=CURRENT_BASKET' => 1                 // Которые являются текущими
            ]
        ]);

        // Снимаем флаг CURRENT_BASKET со всех текущих корзин
        while ($basket = $baskets->fetch()) {
            MBasketTable::update($basket['ID'], ['CURRENT_BASKET' => 0]);
        }

        // Находим корзину для указанного склада
        $basketId = MBasketTable::getList([
            'select' => ['ID'],
            'filter' => [
                '=FUSER_ID' => $fuserId,              // Корзины этого пользователя
                '=STORE_ID' => $storeId,             // Для указанного склада
            ],
        ])->fetch()['ID'];

        // Устанавливаем эту корзину как текущую
        $result = MBasketTable::update($basketId, [
            'CURRENT_BASKET' => 1,
        ]);

        return $result->isSuccess();
    }
}

// ============================================================================
// ИНИЦИАЛИЗАЦИЯ
// ============================================================================

// Создаем свойство "Стандартный склад" в инфоблоке каталога, если его еще нет
// Это свойство будет использоваться для хранения ID стандартного склада товара
if (Loader::includeModule('iblock')) {
    SotbitCustomPropertyCreator::createStandardWarehouseProperty();
}

// Регистрируем обработчик события добавления товара в корзину
// Событие OnSaleBasketItemRefreshData срабатывает при добавлении товара в корзину
EventManager::getInstance()->addEventHandler(
    'sale',                                         // Модуль, который генерирует событие
    'OnSaleBasketItemRefreshData',                  // Название события
    [SotbitCustomBasketRepository::class, 'checkAddedItems'], // Класс и метод обработчика
    false,                                          // Не использовать файл обработчика
    10                                              // Приоритет выполнения (чем меньше, тем раньше)
);
