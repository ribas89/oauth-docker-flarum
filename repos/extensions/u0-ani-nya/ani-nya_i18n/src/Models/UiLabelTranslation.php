<?php

namespace aniNya\I18n\Models;

use Flarum\Database\AbstractModel;

class UiLabelTranslation extends AbstractModel
{
    public function getTable()
    {
        return 'i18n_ui_labels';
    }

    protected $fillable = [
        'label_key',
        'target_lang',
        'source_text',
        'translated_text',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];
}
