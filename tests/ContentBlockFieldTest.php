<?php

use craft\elements\Entry;
use craft\fields\ContentBlock;
use craft\fields\PlainText;
use craft\models\FieldLayout;
use happycog\craftmcp\actions\FieldFormatter;
use happycog\craftmcp\actions\SaveFieldLayout;
use happycog\craftmcp\tools\AddFieldToFieldLayout;
use happycog\craftmcp\tools\AddTabToFieldLayout;
use happycog\craftmcp\tools\CreateEntry;
use happycog\craftmcp\tools\CreateEntryType;
use happycog\craftmcp\tools\CreateField;
use happycog\craftmcp\tools\GetEntryTypes;
use happycog\craftmcp\tools\GetFieldLayout;
use happycog\craftmcp\tools\GetFields;
use happycog\craftmcp\tools\RemoveElementFromFieldLayout;
use happycog\craftmcp\tools\UpdateEntry;
use happycog\craftmcp\tools\UpdateField;

beforeEach(function () {
    // The database rolls back between tests but the memoized field lists do not
    Craft::$app->getFields()->refreshFields();
    \Closure::bind(fn() => FieldFormatter::$fieldCache = null, null, FieldFormatter::class)();

    $this->createContentBlock = function (string $handle = 'hero', array $settings = []): array {
        return Craft::$container->get(CreateField::class)->__invoke(
            type: ContentBlock::class,
            name: ucfirst($handle),
            handle: $handle,
            settings: $settings,
        );
    };

    $this->createTextField = function (string $handle): array {
        return Craft::$container->get(CreateField::class)->__invoke(
            type: PlainText::class,
            name: ucfirst($handle),
            handle: $handle,
        );
    };

    $this->addToLayout = function (int $fieldLayoutId, int $fieldId, string $tabName = 'Content'): array {
        return Craft::$container->get(AddFieldToFieldLayout::class)->__invoke(
            fieldLayoutId: $fieldLayoutId,
            fieldId: $fieldId,
            tabName: $tabName,
            position: ['type' => 'append'],
        );
    };

    // Re-read the field the way a fresh request would, instead of reusing the memoized instance
    $this->reloadField = function (int $fieldId): ContentBlock {
        $fieldsService = Craft::$app->getFields();
        $fieldsService->refreshFields();
        $field = $fieldsService->getFieldById($fieldId);
        expect($field)->toBeInstanceOf(ContentBlock::class);

        return $field;
    };

    // The layout tools save through their own Fields instance, so the app's cached layouts go stale
    $this->forgetCachedLayouts = function (): void {
        (function (): void {
            $this->_layouts = null;
        })->call(Craft::$app->getFields());

        (function (): void {
            $this->_sections = null;
            $this->_entryTypes = null;
        })->call(Craft::$app->getEntries());
    };

    $this->nestedHandles = fn(ContentBlock $field): array => array_map(
        fn($nested) => $nested->handle,
        $field->getFieldLayout()->getCustomFields(),
    );
});

it('gives a new content block field a persisted field layout with a Content tab', function () {
    $result = ($this->createContentBlock)();

    expect($result['fieldLayoutId'])->toBeInt();

    $layout = Craft::$container->get(GetFieldLayout::class)->__invoke(fieldLayoutId: $result['fieldLayoutId']);
    expect(array_column($layout['fieldLayout']['tabs'], 'name'))->toBe(['Content']);
    expect($layout['fieldLayout']['type'])->toBe(\craft\elements\ContentBlock::class);

    $field = ($this->reloadField)($result['fieldId']);
    expect($field->getFieldLayout()->uid)->toBe(Craft::$app->getFields()->getLayoutById($result['fieldLayoutId'])->uid);
});

it('leaves the response for other field types unchanged', function () {
    $result = ($this->createTextField)('heroHeading');

    expect($result)->not->toHaveKey('fieldLayoutId');
});

it('keeps a field layout passed in through settings', function () {
    $heading = ($this->createTextField)('heroHeading');
    $layoutUid = \craft\helpers\StringHelper::UUID();

    $result = ($this->createContentBlock)('hero', [
        'fieldLayouts' => [
            $layoutUid => [
                'tabs' => [[
                    'name' => 'Main',
                    'elements' => [[
                        'type' => \craft\fieldlayoutelements\CustomField::class,
                        'fieldUid' => Craft::$app->getFields()->getFieldById($heading['fieldId'])->uid,
                    ]],
                ]],
            ],
        ],
    ]);

    $field = ($this->reloadField)($result['fieldId']);
    expect($field->getFieldLayout()->uid)->toBe($layoutUid);
    expect(array_map(fn($tab) => $tab->name, $field->getFieldLayout()->getTabs()))->toBe(['Main']);
    expect(($this->nestedHandles)($field))->toBe(['heroHeading']);
});

it('saves fields added to a content block layout on the field itself', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    $subheading = ($this->createTextField)('heroSubheading');

    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);
    $response = ($this->addToLayout)($hero['fieldLayoutId'], $subheading['fieldId']);

    $returnedHandles = array_column($response['fieldLayout']['tabs'][0]['elements'], 'fieldHandle');
    expect($returnedHandles)->toBe(['heroHeading', 'heroSubheading']);

    $field = ($this->reloadField)($hero['fieldId']);
    expect(($this->nestedHandles)($field))->toBe(['heroHeading', 'heroSubheading']);

    $config = Craft::$app->getProjectConfig()->get("fields.{$field->uid}.settings.fieldLayouts");
    expect(json_encode($config))->toContain(Craft::$app->getFields()->getFieldById($heading['fieldId'])->uid);
});

it('saves tabs added to a content block layout on the field itself', function () {
    $hero = ($this->createContentBlock)();

    Craft::$container->get(AddTabToFieldLayout::class)->__invoke(
        fieldLayoutId: $hero['fieldLayoutId'],
        name: 'Media',
        position: ['type' => 'append'],
    );

    $field = ($this->reloadField)($hero['fieldId']);
    expect(array_map(fn($tab) => $tab->name, $field->getFieldLayout()->getTabs()))->toBe(['Content', 'Media']);
});

it('saves elements removed from a content block layout on the field itself', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    $subheading = ($this->createTextField)('heroSubheading');
    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);
    $response = ($this->addToLayout)($hero['fieldLayoutId'], $subheading['fieldId']);

    $headingUid = $response['fieldLayout']['tabs'][0]['elements'][0]['uid'];
    Craft::$container->get(RemoveElementFromFieldLayout::class)->__invoke(
        fieldLayoutId: $hero['fieldLayoutId'],
        elementUid: $headingUid,
    );

    $field = ($this->reloadField)($hero['fieldId']);
    expect(($this->nestedHandles)($field))->toBe(['heroSubheading']);
});

it('keeps the content block layout when the field is updated', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);

    Craft::$container->get(UpdateField::class)->__invoke(fieldId: $hero['fieldId'], name: 'Page Hero');

    $field = ($this->reloadField)($hero['fieldId']);
    expect($field->name)->toBe('Page Hero');
    expect(($this->nestedHandles)($field))->toBe(['heroHeading']);
    expect(Craft::$app->getFields()->getLayoutByUid($field->getFieldLayout()->uid)?->id)->toBe($hero['fieldLayoutId']);
});

it('describes the fields nested in a content block', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);
    Craft::$app->getFields()->refreshFields();

    $fields = collect(Craft::$container->get(GetFields::class)->__invoke())->keyBy('handle');

    expect($fields['hero']['fieldLayoutId'])->toBe($hero['fieldLayoutId']);
    expect(array_column($fields['hero']['fields'], 'handle'))->toBe(['heroHeading']);
    expect($fields['heroHeading'])->not->toHaveKey('fields');
});

it('saves content block values on entries', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    $summary = ($this->createTextField)('heroSummary');
    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);
    ($this->addToLayout)($hero['fieldLayoutId'], $summary['fieldId']);

    $section = Craft::$app->getEntries()->getSectionByHandle('news');
    $entryType = $section->getEntryTypes()[0];
    ($this->addToLayout)($entryType->fieldLayoutId, $hero['fieldId']);
    ($this->forgetCachedLayouts)();

    $response = Craft::$container->get(CreateEntry::class)->__invoke(
        sectionId: $section->id,
        entryTypeId: $entryType->id,
        attributeAndFieldData: [
            'title' => 'Content block entry',
            'hero' => ['fields' => ['heroHeading' => 'Hello from the hero', 'heroSummary' => 'First summary']],
        ],
    );

    $entry = Entry::find()->id($response['entryId'])->one();
    expect($entry->getFieldValue('hero')->getFieldValue('heroHeading'))->toBe('Hello from the hero');
    expect($entry->getFieldValue('hero')->getFieldValue('heroSummary'))->toBe('First summary');

    Craft::$container->get(UpdateEntry::class)->__invoke(
        entryId: $response['entryId'],
        attributeAndFieldData: ['hero' => ['fields' => ['heroSummary' => 'Second summary']]],
    );

    $entry = Entry::find()->id($response['entryId'])->one();
    expect($entry->getFieldValue('hero')->getFieldValue('heroHeading'))->toBe('Hello from the hero');
    expect($entry->getFieldValue('hero')->getFieldValue('heroSummary'))->toBe('Second summary');
});

it('describes content block fields within entry types', function () {
    $hero = ($this->createContentBlock)();
    $heading = ($this->createTextField)('heroHeading');
    ($this->addToLayout)($hero['fieldLayoutId'], $heading['fieldId']);

    $entryType = Craft::$container->get(CreateEntryType::class)->__invoke(name: 'Landing Page', handle: 'landingPage');
    ($this->addToLayout)($entryType['fieldLayoutId'], $hero['fieldId']);
    ($this->forgetCachedLayouts)();

    $result = Craft::$container->get(GetEntryTypes::class)->__invoke(entryTypeIds: [$entryType['entryTypeId']]);
    $heroField = collect($result[0]['fields'])->firstWhere('handle', 'hero');

    expect($heroField['fieldLayoutId'])->toBe($hero['fieldLayoutId']);
    expect(array_column($heroField['fields'], 'handle'))->toBe(['heroHeading']);
});

it('refuses to save a content block layout that no field owns', function () {
    $orphan = new FieldLayout([
        'type' => \craft\elements\ContentBlock::class,
        'uid' => \craft\helpers\StringHelper::UUID(),
    ]);

    expect(fn() => Craft::$container->get(SaveFieldLayout::class)($orphan))
        ->toThrow(RuntimeException::class, 'No Content Block field uses the field layout');
});
