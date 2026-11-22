<?php namespace app\tests;

use app\controllers\apiv1\UploadController;
use app\models\FileModel;
use app\models\UploadModel;
use app\services\glide\FigureURLBuilderFactory;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\UploadedFile;
use League\Glide\Signatures\Signature;
use League\Glide\Urls\UrlBuilder as SignedUrlBuilder;
use League\Glide\Urls\UrlBuilderFactory;
use spitfire\collection\Collection;
use spitfire\core\config\Configuration;
use spitfire\core\http\URLBuilder;
use spitfire\model\ModelFactory;
use spitfire\model\QueryBuilderBuilder;
use spitfire\storage\DriveDispatcher;

/**
 * The upload response must hand out per-path delivery urls:
 *
 * - `url` is the processed rendition, served by the image handler on
 *   /image/ (or /video/ for animated uploads).
 * - `download` is the raw original, served by the attachment handler
 *   on /download/.
 *
 * Both are signed with the figure secret so the delivery handlers
 * accept them, and the signature must validate against the full
 * request path of its own url.
 */
class UploadControllerTest extends UnitTest
{
	const SIGN_KEY  = 'unit-test-figure-secret';
	const UPLOAD_ID = 42;
	
	protected string $pngFile = '';
	
	public function setUp(): void
	{
		parent::setUp();
		
		# A real 64x48 PNG on disk, so Animated::isAnimated() and
		# LQIP::generate() can read actual bytes and the PSR-7 stream
		# metadata uri points at a readable file.
		$this->pngFile = tempnam(sys_get_temp_dir(), 'upload-test-') . '.png';
		$image         = imagecreatetruecolor(64, 48);
		$color         = imagecolorallocate($image, 120, 60, 60);
		imagefill($image, 0, 0, $color);
		imagepng($image, $this->pngFile);
		imagedestroy($image);
		
		# The controller reads the storage target and the signed url
		# builder from the framework singleton. Register them exactly
		# like the real bootstrap: builder on /image/, signed with the
		# figure secret (GlideServiceProvider).
		spitfire()->provider()->set(Configuration::class, new Configuration([
			'storage' => ['writeto' => 'local'],
		]));
		spitfire()->provider()->set(SignedUrlBuilder::class, UrlBuilderFactory::create('/image/', self::SIGN_KEY));
	}
	
	public function tearDown(): void
	{
		if ($this->pngFile !== '' && is_file($this->pngFile)) {
			unlink($this->pngFile);
		}
		
		$this->pngFile = '';
		parent::tearDown();
	}
	
	/**
	 * The rendition in `url` is served by the image handler, so it must
	 * live on /image/ and carry a signature valid for that full path.
	 */
	public function testRenditionUrlIsServedByTheImageHandler(): void
	{
		$parts = $this->responseUrl('url');
		
		$this->assertMatchesRegularExpression(
			sprintf('#^/image/%d/\d+/[0-9a-f]{20}$#', self::UPLOAD_ID),
			$parts['path'],
			'`url` must be a signed rendition on the image handler path'
		);
		
		$this->assertValidSignature($parts['path'], $parts['params']);
	}
	
	/**
	 * The raw original in `download` is served by the attachment
	 * handler, so it must live on /download/ and carry a signature
	 * valid for that full path.
	 */
	public function testDownloadUrlIsServedByTheDownloadHandler(): void
	{
		$parts = $this->responseUrl('download');
		
		$this->assertMatchesRegularExpression(
			sprintf('#^/download/%d/\d+/[0-9a-f]{20}$#', self::UPLOAD_ID),
			$parts['path'],
			'`download` must be a signed raw file on the attachment handler path'
		);
		
		$this->assertValidSignature($parts['path'], $parts['params']);
	}
	
	/**
	 * Runs the controller against an uploaded still image and returns
	 * the given response url split into path and query params.
	 *
	 * @return array{path: string, params: array}
	 */
	protected function responseUrl(string $field): array
	{
		$response = (new UploadController(
			$this->request(),
			$this->factory(),
			$this->storage(),
			new URLBuilder($this->request(), new Collection(), '/'),
			new FigureURLBuilderFactory(self::SIGN_KEY)
		))->upload();
		
		$this->assertSame(200, $response->getStatusCode(), 'the upload succeeds');
		
		$body = json_decode((string) $response->getBody(), true);
		$this->assertArrayHasKey($field, $body, "the response carries `$field`");
		
		$parts  = parse_url($body[$field]);
		$params = [];
		parse_str($parts['query'], $params);
		
		return ['path' => $parts['path'], 'params' => $params];
	}
	
	/**
	 * The signature must be a 32-hex md5 and verify against the full
	 * request path of the url it is attached to.
	 */
	protected function assertValidSignature(string $path, array $params): void
	{
		$this->assertArrayHasKey('w', $params, 'the width param is passed through');
		$this->assertArrayHasKey('s', $params, 'the url carries a signature');
		$this->assertMatchesRegularExpression('#^[0-9a-f]{32}$#', $params['s'], 'the signature is an md5 hex string');
		
		# Throws a SignatureException if the signature does not match.
		# validateRequest expects the full params, signature included.
		(new Signature(self::SIGN_KEY))->validateRequest($path, $params);
	}
	
	/**
	 * The incoming request, with the uploaded file registered the way
	 * the framework hands it to the controller.
	 */
	protected function request(): ServerRequest
	{
		$upload = new UploadedFile($this->pngFile, filesize($this->pngFile), UPLOAD_ERR_OK, 'photo.png', 'image/png');
		
		return (new ServerRequest('POST', '/api/v1/upload'))->withUploadedFiles(['upload' => $upload]);
	}
	
	/**
	 * A model factory that reports no duplicate md5 exists and hands
	 * back faked models: the new file and the new upload.
	 */
	protected function factory(): ModelFactory
	{
		$file   = $this->makeFileModel();
		$upload = $this->makeUploadModel();
		
		$factory = $this->createMock(ModelFactory::class);
		$factory->method('from')->willReturn(
			new class extends QueryBuilderBuilder
			{
				public function __construct()
				{
				}
				
				public function __call(string $method, array $parameters): mixed
				{
					return $method === 'first'? null : $this;
				}
			}
		);
		$factory->method('create')->willReturnCallback(
			function (string $class) use ($file, $upload) {
				return $class === FileModel::class? $file : $upload;
			}
		);
		
		return $factory;
	}
	
	/**
	 * A file model standing in for the stored upload: a still PNG with
	 * a known md5, size and lqip.
	 */
	protected function makeFileModel(): FileModel
	{
		$file = $this->createMock(FileModel::class);
		$file->method('getAnimated')->willReturn(false);
		$file->method('getContentType')->willReturn('image/png');
		$file->method('getMD5')->willReturn(md5_file($this->pngFile));
		$file->method('getLength')->willReturn((string) filesize($this->pngFile));
		$file->method('getLQIP')->willReturn('data:image/webp;base64,QUJD');
		
		return $file;
	}
	
	/**
	 * The upload model for the new row, with a stable id and secret.
	 */
	protected function makeUploadModel(): UploadModel
	{
		$upload = $this->createMock(UploadModel::class);
		$upload->method('getId')->willReturn(self::UPLOAD_ID);
		$upload->method('getSecret')->willReturn('9f86d081884c7d659a2d');
		
		return $upload;
	}
	
	/**
	 * A storage driver that keeps the uploaded bytes in memory and
	 * returns them as the written stream.
	 */
	protected function storage(): DriveDispatcher
	{
		$storage = $this->createMock(DriveDispatcher::class);
		$storage->method('writeStream')->willReturnCallback(
			function ($location, $stream) {
				return new Stream(fopen($this->pngFile, 'rb'));
			}
		);
		
		return $storage;
	}
}
