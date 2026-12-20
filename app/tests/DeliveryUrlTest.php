<?php namespace app\tests;

use League\Glide\Signatures\Signature;
use League\Glide\Signatures\SignatureException;
use League\Glide\Urls\UrlBuilderFactory;

/**
 * Regression tests for the signed delivery URL contract.
 *
 * The upload response generates URLs of the shape
 * /download/{id}/{expires}/{salt}?w=700&s=<md5>, and the web delivery
 * handlers (open-ended routes) validate them against the FULL request
 * path — the salt is part of the signed path, not a query parameter.
 */
class DeliveryUrlTest extends UnitTest
{
	/**
	 * The signing key behind the container's SignatureInterface
	 * (config('figure.secret')).
	 *
	 * @var string
	 */
	protected $signKey;
	
	public function setUp(): void
	{
		parent::setUp();
		
		$this->signKey = 'unit-test-figure-secret';
	}
	
	/**
	 * Exactly what UploadController::upload() does: set the builder's
	 * base URL to /download/, build {id}/{expires}/{salt} and pass w=700.
	 *
	 * @param int    $id      Upload id
	 * @param int    $expires Unix timestamp
	 * @param string $salt    Per-request signature salt
	 *
	 * @return string The generated URL
	 */
	protected function generateUploadUrl(int $id, int $expires, string $salt): string
	{
		$builder = UrlBuilderFactory::create('/download/', $this->signKey);
		
		return $builder->getUrl(
			sprintf('%d/%s/%s', $id, $expires, $salt),
			['w' => 700]
		);
	}
	
	public function testGeneratedUrlHasTheDocumentedShape(): void
	{
		$url = $this->generateUploadUrl(123, 1766000000, '9f86d081884c7d659a2d');
		
		# s is a single MD5 of signKey . ':' . path . '?' . sorted-params.
		$expectedSignature = md5(
			$this->signKey.':download/123/1766000000/9f86d081884c7d659a2d?w=700'
		);
		
		$this->assertSame(
			sprintf('/download/123/1766000000/9f86d081884c7d659a2d?w=700&s=%s', $expectedSignature),
			$url
		);
	}
	
	public function testGeneratedUrlValidatesAgainstTheFullRequestPath(): void
	{
		$url = $this->generateUploadUrl(123, 1766000000, '9f86d081884c7d659a2d');
		
		$parts = parse_url($url);
		$query = [];
		parse_str($parts['query'], $query);
		
		$this->assertArrayHasKey('w', $query);
		$this->assertArrayHasKey('s', $query);
		
		# The handler validates the full request path (salt included)
		# with the container's SignatureInterface. No exception = pass.
		(new Signature($this->signKey))->validateRequest($parts['path'], $query);
		
		$this->assertTrue(true);
	}
	
	public function testTamperedPathFailsValidation(): void
	{
		$url = $this->generateUploadUrl(123, 1766000000, '9f86d081884c7d659a2d');
		
		$parts = parse_url($url);
		$query = [];
		parse_str($parts['query'], $query);
		
		$this->expectException(SignatureException::class);
		
		# Someone re-pointed the signed URL at a different upload.
		(new Signature($this->signKey))->validateRequest('/download/999/1766000000/9f86d081884c7d659a2d', $query);
	}
	
	public function testTamperedSignatureFailsValidation(): void
	{
		$url = $this->generateUploadUrl(123, 1766000000, '9f86d081884c7d659a2d');
		
		$parts = parse_url($url);
		$query = [];
		parse_str($parts['query'], $query);
		$query['s'] = str_repeat('0', 32);
		
		$this->expectException(SignatureException::class);
		
		(new Signature($this->signKey))->validateRequest($parts['path'], $query);
	}
	
	public function testMissingSignatureFailsValidation(): void
	{
		$this->expectException(SignatureException::class);
		
		(new Signature($this->signKey))->validateRequest('/download/123/1766000000/9f86d081884c7d659a2d', ['w' => 700]);
	}
	
	public function testWebRoutesDeclareTheSignedDeliveryHandlers(): void
	{
		$routes = file_get_contents(__DIR__.'/../../resources/routes.web.php');
		
		# Open-ended (prefix) routes — they match the three-segment
		# signed URLs the upload response generates.
		$this->assertStringContainsString("'/image/{uploadid}/{expires}'", $routes);
		$this->assertStringContainsString("scope('/video')", $routes);
		$this->assertStringContainsString("'/{uploadid}/{expires}'", $routes);
		$this->assertStringContainsString("'/download/{uploadid}/{expires}'", $routes);
		$this->assertStringContainsString('validateRequest', $routes);
	}
}
