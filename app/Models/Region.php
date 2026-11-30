<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Region extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $region) {
            if (empty($region->slug) && !empty($region->name_es)) {
                $region->slug = Str::slug($region->name_es);
            }
        });
    }

    public function tours(): HasMany
    {
        return $this->hasMany(Tour::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function getNameAttribute(): string
    {
        $locale = app()->getLocale();
        return $this->{"name_{$locale}"} ?: $this->name_es;
    }

    public function getDescriptionAttribute(): ?string
    {
        $locale = app()->getLocale();
        return $this->{"description_{$locale}"} ?: $this->description_es;
    }

    public function getEyebrowAttribute(): ?string
    {
        $locale = app()->getLocale();
        return $this->{"eyebrow_{$locale}"} ?: $this->eyebrow_es;
    }

    /** Contenido SEO (HTML del editor) en el idioma activo, con fallback a español. */
    public function getSeoContentAttribute(): ?string
    {
        $locale = app()->getLocale();
        $value = $this->{"seo_content_{$locale}"} ?? null;

        if ($this->hasVisibleText($value)) {
            return $value;
        }

        return $this->hasVisibleText($this->seo_content_es) ? $this->seo_content_es : null;
    }

    /** El mismo contenido ya sanitizado (lista blanca), seguro para imprimir con {!! !!}. Vacío = ''. */
    public function getSeoContentHtmlAttribute(): string
    {
        return \App\Support\SeoContentHtml::clean($this->seo_content);
    }

    /**
     * Texto alternativo de la imagen de la región en el idioma activo. Si ese idioma no tiene uno cargado
     * (el alt en español no sirve para EN/PT), se genera: "Tours en {nombre}" / "Tours in {name}" / "Tours em {nome}".
     */
    public function getImageAltAttribute(): string
    {
        $locale = app()->getLocale();
        $alt = trim((string) ($this->{"image_alt_{$locale}"} ?? ''));

        if ($alt === '') {
            $prefix = ['es' => 'Tours en', 'en' => 'Tours in', 'pt' => 'Tours em'][$locale] ?? 'Tours en';
            $alt = $prefix.' '.$this->name;
        }

        return $alt;
    }

    private function hasVisibleText(?string $html): bool
    {
        return $html !== null && trim(strip_tags($html)) !== '';
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
