<?php namespace app\middleware;

use app\figure\TranscodeLimiter;
use app\glide\ffmpeg\Server as FfmpegServer;
use app\models\UploadModel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ServerRequestInterface;
use spitfire\core\Response;
use spitfire\io\stream\Stream;

/**
 * Applies a concurrency limit to the /video/ delivery route.
 *
 * On a cache hit the request is passed straight through to the route handler
 * (the handler serves it via Glide, exactly as before). On a miss, the
 * middleware tries to acquire one transcoding slot from the pool; if every
 * slot is held it answers 429 with a Retry-After header instead of letting
 * the transcode run and saturate the worker.
 *
 * The limiter itself is a pure unit — the cache check mirrors the exact
 * call the route/Glide pipeline would make against the same path and query
 * params, so a "hit" here always means a hit in the handler.
 */
class VideoTranscodeMiddleware implements MiddlewareInterface
{
	private TranscodeLimiter $limiter;
	private int $retryAfter;
	
	public function __construct(TranscodeLimiter $limiter, int $retryAfter = 60)
	{
		$this->limiter = $limiter;
		$this->retryAfter = $retryAfter;
	}
	
	/**
	 * Build the middleware from the figure.transcode config block:
	 * max_parallel (how many transcodes may run concurrently) and
	 * retry_after (seconds advertised in the Retry-After header).
	 */
	public static function fromConfig(): self
	{
		$max = config('figure.transcode.max_parallel', 5);
		$retry = config('figure.transcode.retry_after', 60);
		
		return new self(
			new TranscodeLimiter(is_int($max) ? $max : 5, sys_get_temp_dir()),
			is_int($retry) ? $retry : 60
		);
	}
	
	/**
	 * @param ServerRequestInterface $request
	 * @param RequestHandlerInterface $handler
	 * @throws \spitfire\provider\NotFoundException When the upload cannot be found
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 * @throws \LogicException When the slot was already released
	 */
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		$uploadId = $this->extractUploadId($request);
		
		if ($uploadId === null) {
			return $handler->handle($request);
		}
		
		$upload = db()->find(UploadModel::class, $uploadId);
		
		if ($upload === null) {
			return $handler->handle($request);
		}
		
		$file = $upload->getFile();
		
		if ($file === null) {
			return $handler->handle($request);
		}
		
		[$drive, $path] = storage()->pathInfo($file->getFileName());
		
		$glide = spitfire()->provider()->get(FfmpegServer::class);
		$glide->setSource($drive->fly());
		
		if ($glide->cacheFileExists($path, $request->getQueryParams())) {
			return $handler->handle($request);
		}
		
		$slot = $this->limiter->acquire();
		
		if ($slot === null) {
			return $this->tooManyRequests();
		}
		
		try {
			return $handler->handle($request);
		} finally {
			$this->limiter->release($slot);
		}
	}
	
	/**
	 * @param ServerRequestInterface $request
	 */
	private function extractUploadId(ServerRequestInterface $request): ?string
	{
		$segments = array_values(array_filter(explode('/', $request->getUri()->getPath()), fn($segment) => $segment !== ''));
		
		$index = array_search('video', $segments);
		
		if ($index === false || !isset($segments[$index + 1])) {
			return null;
		}
		
		return $segments[$index + 1];
	}
	
	/**
	 * @throws \InvalidArgumentException
	 * @throws \RuntimeException
	 */
	private function tooManyRequests(): ResponseInterface
	{
		return (new Response(Stream::fromString(''), 429))
			->withHeader('Retry-After', (string) $this->retryAfter);
	}
}
