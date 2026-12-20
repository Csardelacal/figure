<?php namespace app\figure;

/**
 * A held transcoding slot: the locked lockfile behind the Limiter's
 * "acquire" call.
 *
 * Holds the raw file handle so it can provide the unlock mechanics
 * (flock LOCK_UN + fclose) without leaking the resource type into the
 * limiter's API surface. A slot may only be released once; re-releasing
 * throws.
 */
class TranscodeSlot
{
	/**
	 * @var resource
	 */
	private $handle;
	
	private bool $released = false;
	
	/**
	 * @param resource $handle
	 */
	public function __construct($handle)
	{
		$this->handle = $handle;
	}
	
	/**
	 * Release the underlying lock and close the handle.
	 *
	 * @throws \LogicException When the slot was already released
	 */
	public function unlock(): void
	{
		if ($this->released) {
			throw new \LogicException('Transcode slot already released');
		}
		
		$this->released = true;
		flock($this->handle, LOCK_UN);
		fclose($this->handle);
	}
}
