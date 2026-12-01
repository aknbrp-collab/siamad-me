<?php

namespace App\Enums;

/**
 * Where an article belongs on the website (after-deploy D61). The value is the slug sent to the CMS.
 */
enum ArticleCategory: string
{
    case KajianHadits = 'kajian-hadits';
    case KajianUmum = 'kajian-umum';
    case Mozaik = 'mozaik';

    public function label(): string
    {
        return match ($this) {
            self::KajianHadits => 'Kajian Hadits',
            self::KajianUmum => 'Kajian Umum',
            self::Mozaik => 'Mozaik',
        };
    }
}
