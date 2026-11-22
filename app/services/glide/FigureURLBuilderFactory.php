<?php

declare(strict_types=1);

namespace app\services\glide;

use League\Glide\Urls\UrlBuilder;
use League\Glide\Urls\UrlBuilderFactory;

class FigureURLBuilderFactory
{
	
	private string $key;
	
	public const IMAGE_ENDPOINT = '/image';
	public const VIDEO_ENDPOINT = '/video';
	public const DOWNLOAD_ENDPOINT = '/download';
	
	public function __construct(string $key)
	{
		$this->key = $key;
	}

	public function image(): UrlBuilder
	{
		$builder = UrlBuilderFactory::create(self::IMAGE_ENDPOINT, $this->key);
		return $builder;
	}
	
	public function video(): UrlBuilder
	{
		$builder = UrlBuilderFactory::create(self::VIDEO_ENDPOINT, $this->key);
		return $builder;
	}
	
	public function download(): UrlBuilder
	{
		$builder = UrlBuilderFactory::create(self::DOWNLOAD_ENDPOINT, $this->key);
		return $builder;
	}
}