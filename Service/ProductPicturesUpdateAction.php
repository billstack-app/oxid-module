<?php

/**
 * This file is part of billstack/oxid-module, licensed under GPL-3.0-only.
 */

namespace Billstack\OxidModule\Service;

use Billstack\OxidModule\Core\ApiException;
use Billstack\OxidModule\Core\Db;
use Billstack\OxidModule\Core\Http;
use Billstack\OxidModule\Core\Input;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Core\Field;

/**
 * POST product_pictures_update: replaces the pictures of one existing article or variant.
 *
 * Every file is in place before the article is saved, and it is saved once, so the shop shows
 * either the old pictures or the new ones. The files of the old pictures stay (PictureFolder).
 */
class ProductPicturesUpdateAction implements Action
{
    public function handle(): array
    {
        $body = Http::jsonBody();
        Input::onlyKeys($body, ['id', 'expected', 'files']);
        $articleId = Input::oxid(isset($body['id']) ? $body['id'] : null, 'invalid_id');
        $expected = $this->names($body, 'expected');
        $files = array_key_exists('files', $body) ? $this->names($body, 'files') : [];
        if ($files === []) {
            throw ApiException::unprocessable('no_pictures');
        }
        $duplicates = array_values(array_unique(array_diff_key($files, array_unique($files))));
        if ($duplicates !== []) {
            throw ApiException::unprocessable('duplicate_pictures', ['files' => $duplicates]);
        }

        $db = Db::connection();
        $db->startTransaction();
        try {
            // Without the row lock an order placed now would lose its stock change: Article::save()
            // writes back every column the model has loaded.
            $locked = Db::row('SELECT OXID AS oxid FROM oxarticles WHERE OXID = ? FOR UPDATE', [$articleId]);
            $article = $locked === null ? null : ArticleLoader::forWriting($articleId);
            if ($article === null) {
                throw ApiException::notFound('product_not_found');
            }
            $changed = $this->replace($article, $expected, $files);
            $db->commitTransaction();
        } catch (\Throwable $exception) {
            $db->rollbackTransaction();
            throw $exception;
        }

        $stored = ArticleLoader::forWriting($articleId);
        if ($stored === null) {
            throw ApiException::notFound('product_not_found');
        }

        return ['product' => (new ArticlePictures($stored))->toArray(), 'changed' => $changed];
    }

    /**
     * @return bool false when the article has exactly these pictures already
     *
     * @throws ApiException
     */
    private function replace(Article $article, array $expected, array $files): bool
    {
        $pictures = new ArticlePictures($article);
        if ($pictures->isDerived()) {
            throw new ApiException(409, 'product_derived');
        }
        if (count($files) > $pictures->max()) {
            throw ApiException::unprocessable('too_many_pictures', ['max' => $pictures->max()]);
        }

        $current = $pictures->slots();
        $wanted = array_combine(array_keys($current), array_pad($files, count($current), ''));
        // Before the comparison with $expected: a repeat after a lost answer finds its own pictures.
        if ($wanted === $current) {
            return false;
        }
        if (array_diff(array_filter($current, 'strlen'), $expected) !== []) {
            throw new ApiException(409, 'pictures_changed', ['product' => $pictures->toArray()]);
        }

        $this->placeFiles($current, array_filter($wanted, 'strlen'));

        foreach ($wanted as $slot => $file) {
            $article->{'oxarticles__oxpic' . $slot} = new Field($file, Field::T_RAW);
        }
        // Empty, the shop makes thumbnail and icon from the first picture.
        $article->oxarticles__oxthumb = new Field('', Field::T_RAW);
        $article->oxarticles__oxicon = new Field('', Field::T_RAW);
        // Article::save() always writes the long text, and would fetch the parent's for a variant.
        $article->setArticleLongDesc((new ProductReader())->ownLongDescription((string) $article->getId()));
        $article->save();

        return true;
    }

    /**
     * Copies every file into the folder of its slot. Checks all of them before the first copy.
     *
     * @param string[] $current stored values by slot
     * @param string[] $wanted  files by slot
     *
     * @throws ApiException
     */
    private function placeFiles(array $current, array $wanted)
    {
        $folder = new PictureFolder();
        $sources = [];
        $missing = [];
        $taken = [];
        foreach ($wanted as $slot => $file) {
            $source = $this->sourceSlot($folder, $current, $file);
            if ($source === null) {
                $missing[] = $file;
            } elseif ($source !== $slot && !$folder->has($slot, $file)) {
                $sources[$slot] = $source;
            } elseif ($source !== $slot && !$folder->isSame($source, $slot, $file)) {
                // OXID keeps names unique per folder only: this file belongs to another picture.
                $taken[] = $file;
            }
        }
        if ($missing !== []) {
            throw ApiException::unprocessable('picture_missing', ['files' => $missing]);
        }
        if ($taken !== []) {
            throw ApiException::unprocessable('picture_name_taken', ['files' => $taken]);
        }

        foreach ($sources as $slot => $source) {
            $folder->copy($source, $slot, $wanted[$slot]);
        }
    }

    /**
     * The folder that holds the file: where the article shows it today, else the first one that has
     * it. Any other name than an uploaded or a stored one is not looked up at all.
     *
     * @return int|null
     */
    private function sourceSlot(PictureFolder $folder, array $current, string $file)
    {
        $own = array_keys($current, $file, true);
        if ($own === [] && !PictureFolder::isUploadName($file)) {
            return null;
        }
        foreach (array_merge($own, range(1, ProductReader::MAX_PICTURES)) as $slot) {
            if ($folder->has($slot, $file)) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * A list of stored picture values.
     *
     * @return string[]
     *
     * @throws ApiException
     */
    private function names(array $body, string $key): array
    {
        $names = isset($body[$key]) ? $body[$key] : null;
        if (!is_array($names) || array_values($names) !== $names) {
            throw ApiException::unprocessable('invalid_' . $key);
        }
        foreach ($names as $name) {
            if (!is_string($name) || $name === '') {
                throw ApiException::unprocessable('invalid_' . $key);
            }
        }

        return $names;
    }
}
