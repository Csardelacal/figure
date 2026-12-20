<?php namespace app\figure;

/**
 * Bounded pool of file locks used to limit how many transcode jobs may run
 * concurrently on a single worker.
 *
 * The lockfiles (transcode1..transcodeN inside the lock directory) are
 * shared by every limiter instance pointing at the same directory, so a
 * limit is enforced across processes on the same host — the natural scope
 * of the "number of transcodes an app worker can run in parallel".
 *
 * The limiter is intentionally a pure unit: no engine, no DB, no container.
 */
class TranscodeLimiter
{
	private int $maxParallel;
	private string $lockDir;
	
	/**
	 * @param int    $maxParallel Maximum number of concurrent acquisitions
	 * @param string $lockDir     Directory holding the transcode1..transcodeN lockfiles
	 */
	public function __construct(int $maxParallel, string $lockDir)
	{
		$this->maxParallel = $maxParallel;
		$this->lockDir = rtrim($lockDir, '/');
	}
	
	/**
	 * Try to acquire one slot in the pool, non-blocking.
	 *
	 * @return TranscodeSlot|null The acquired slot, or null when every slot is held
	 */
	public function acquire(): ?TranscodeSlot
	{
		for ($slot = 1; $slot <= $this->maxParallel; $slot++) {
			$handle = fopen($this->lockDir . '/transcode' . $slot, 'c');
			
			if ($handle === false) {
				continue;
			}
			
			if (flock($handle, LOCK_EX | LOCK_NB)) {
				return new TranscodeSlot($handle);
			}
			
			fclose($handle);
		}
		
		return null;
	}
	
	/**
	 * Release a previously acquired slot.
	 *
	 * @param TranscodeSlot $slot
	 * @throws \LogicException When the slot was already released
	 */
	public function release(TranscodeSlot $slot): void
	{
		$slot->unlock();
	}
}
