<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\Db;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Core\Registry;

/**
 * The own pictures of one article (OXPIC1 to OXPIC12), without the ones a variant shows from its
 * parent. Expects an article from ArticleLoader::forWriting().
 */
class ArticlePictures
{
    /** @var Article */
    private $article;

    public function __construct(Article $article)
    {
        $this->article = $article;
    }

    /**
     * An article the Enterprise Edition passes on from another shop.
     */
    public function isDerived(): bool
    {
        return $this->article->isDerived() || (int) $this->article->oxarticles__oxshopid->value !== Db::shopId();
    }

    /**
     * Stored values by slot, '' for an empty one. Only slots whose column exists.
     *
     * @return string[] [1 => 'a.jpg', 2 => '', ...]
     */
    public function slots(): array
    {
        $slots = [];
        for ($slot = 1; $slot <= ProductReader::MAX_PICTURES; $slot++) {
            $property = 'oxarticles__oxpic' . $slot;
            if (!$this->article->isPropertyLoaded($property)) {
                break;
            }
            $file = (string) $this->article->$property->getRawValue();
            $slots[$slot] = in_array(basename($file), ['', 'nopic.jpg'], true) ? '' : $file;
        }

        return $slots;
    }

    /**
     * How many pictures the shop shows for an article: iPicCount (OXID's default is 7 in 6.1 and
     * 12 in 6.5), at most the existing columns.
     */
    public function max(): int
    {
        $columns = count($this->slots());
        $shown = (int) Registry::getConfig()->getConfigParam('iPicCount');

        return $shown > 0 ? min($shown, $columns) : $columns;
    }

    /**
     * The JSON representation. `url` is the one `products` lists under `images`.
     */
    public function toArray(): array
    {
        $pictures = [];
        foreach (array_filter($this->slots(), 'strlen') as $slot => $file) {
            $url = $this->article->getMasterZoomPictureUrl($slot);
            $pictures[] = ['file' => $file, 'url' => is_string($url) && $url !== '' ? $url : null];
        }

        return ['id' => (string) $this->article->getId(), 'pictures' => $pictures, 'max' => $this->max()];
    }
}
