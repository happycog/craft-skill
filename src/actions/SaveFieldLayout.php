<?php

namespace happycog\craftmcp\actions;

use Craft;
use craft\elements\Address;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\User;
use craft\fields\ContentBlock;
use craft\models\FieldLayout;
use craft\services\Fields;

class SaveFieldLayout
{
    public function __construct(
        protected Fields $fieldsService,
        protected ClearFieldLayoutCache $clearFieldLayoutCache,
        protected NormalizeAddressFieldLayoutForSave $normalizeAddressFieldLayoutForSave,
        protected NormalizeUserFieldLayoutForSave $normalizeUserFieldLayoutForSave,
    ) {
    }

    public function __invoke(FieldLayout $fieldLayout): bool
    {
        if ($fieldLayout->type === Address::class) {
            $addressFieldLayout = ($this->normalizeAddressFieldLayoutForSave)($fieldLayout);

            ($this->clearFieldLayoutCache)();
            return $this->fieldsService->saveLayout($addressFieldLayout);
        }

        if ($fieldLayout->type === User::class) {
            $userFieldLayout = ($this->normalizeUserFieldLayoutForSave)($fieldLayout);

            ($this->clearFieldLayoutCache)();
            return $this->fieldsService->saveLayout($userFieldLayout);
        }

        if ($fieldLayout->type === ContentBlockElement::class) {
            return $this->saveContentBlockLayout($fieldLayout);
        }

        return $this->fieldsService->saveLayout($fieldLayout);
    }

    // A Content Block's layout lives in its field's settings, so saving only the layout row would be
    // lost the next time the field loads. Save it through the owning field instead.
    private function saveContentBlockLayout(FieldLayout $fieldLayout): bool
    {
        // The project config handler that applies a field save looks the field up on the app's Fields service
        $fieldsService = Craft::$app->getFields();

        $field = null;
        foreach ($fieldsService->getAllFields(false) as $candidate) {
            if ($candidate instanceof ContentBlock && $candidate->getFieldLayout()->uid === $fieldLayout->uid) {
                $field = $candidate;
                break;
            }
        }

        throw_unless($field instanceof ContentBlock, "No Content Block field uses the field layout with ID {$fieldLayout->id}");

        $field->setFieldLayout($fieldLayout);

        return $fieldsService->saveField($field);
    }
}
