<?php namespace app\tests;

use app\figure\pipeline\image\ImagePipelineContext;

/**
 * Regression test for ImagePipelineContext::render(): an unsupported format
 * must fail loudly with an InvalidArgumentException instead of falling off
 * the end of the method and returning null against the declared Stream
 * return type.
 */
class ImagePipelineContextTest extends UnitTest
{
	public function testRenderThrowsOnUnsupportedFormat()
	{
		$context = new ImagePipelineContext(imagecreatetruecolor(1, 1), 1, 1, 0);
		
		$this->expectException(\InvalidArgumentException::class);
		$context->render('image/tiff');
	}
}
