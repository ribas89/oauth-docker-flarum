<?php

namespace aniNya\I18n\Models;

use Flarum\Database\AbstractModel;
use aniNya\I18n\Service\LegacyTranslationEnvelope;

class I18nTranslation extends AbstractModel
{
    public function getTable()
    {
        return 'i18n_translations';
    }

    protected $fillable = [
        'discussion_id',
        'field',
        'target_lang',
        'source_text',
        'translated_text',
        'engine',
    ];

    protected $casts = [
        'discussion_id' => 'integer',
        'created_at'    => 'datetime',
        'updated_at'    => 'datetime',
    ];

    public function discussion()
    {
        return $this->belongsTo(\Flarum\Discussion\Discussion::class);
    }

    /**
     * Repair legacy AI JSON envelopes without using or storing source-language metadata.
     */
    public function normalizeLegacyTranslationPayload(): bool
    {
        $translation = LegacyTranslationEnvelope::extract((string) $this->translated_text);

        if ($translation === null || $translation === trim((string) $this->translated_text)) {
            return false;
        }

        $this->translated_text = $translation;
        $this->save();

        return true;
    }

}
