<?php namespace app\tests;

use app\figure\TranscodeLimiter;
use app\figure\TranscodeSlot;

/**
 * Unit tests for the transcode slot limiter.
 *
 * The limiter is a pure unit (no engine, no DB): it manages a fixed pool
 * of lockfiles (transcode1..transcodeN) in a lock directory such that at
 * most N holders exist at a time across all limiter instances sharing the
 * same directory.
 */
class TranscodeLimiterTest extends UnitTest
{
	private string $lockDir;
	
	public function setUp(): void
	{
		parent::setUp();
		
		$this->lockDir = sys_get_temp_dir() . '/figure-limit-' . uniqid('', true);
		mkdir($this->lockDir, 0755, true);
	}
	
	public function tearDown(): void
	{
		parent::tearDown();
		
		foreach (glob($this->lockDir . '/*') as $file) {
			@unlink($file);
		}
		@rmdir($this->lockDir);
	}
	
	public function testAcquiresOneSlotPerLockfile(): void
	{
		$limiter = new TranscodeLimiter(2, $this->lockDir);
		
		$first = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $first, 'First acquire should succeed');
		
		$second = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $second, 'Second acquire should succeed');
		$this->assertNotSame($first, $second);
	}
	
	public function testReturnsNullWhenThePoolIsExhausted(): void
	{
		$limiter = new TranscodeLimiter(2, $this->lockDir);
		
		$lock1 = $limiter->acquire();
		$lock2 = $limiter->acquire();
		$lock3 = $limiter->acquire();
		
		$this->assertInstanceOf(TranscodeSlot::class, $lock1);
		$this->assertInstanceOf(TranscodeSlot::class, $lock2);
		$this->assertNull($lock3, 'Third acquire past the configured limit must fail');
	}
	
	public function testReleasedSlotCanBeReacquired(): void
	{
		$limiter = new TranscodeLimiter(1, $this->lockDir);
		
		$first = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $first);
		
		$this->assertNull($limiter->acquire(), 'Second acquire must fail while the slot is held');
		
		$limiter->release($first);
		
		$again = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $again, 'A released slot must be acquirable again');
		$limiter->release($again);
	}
	
	public function testPoolIsSharedAcrossInstancesWithTheSameDirectory(): void
	{
		$first = new TranscodeLimiter(1, $this->lockDir);
		$second = new TranscodeLimiter(1, $this->lockDir);
		
		$lock1 = $first->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $lock1);
		
		$lock2 = $second->acquire();
		$this->assertNull($lock2, 'A second instance sharing the lock dir must still see the held slot');
		
		$first->release($lock1);
	}
	
	public function testAcquireIsNonblocking(): void
	{
		$limiter = new TranscodeLimiter(1, $this->lockDir);
		
		$lock = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $lock);
		
		$start = microtime(true);
		$this->assertNull($limiter->acquire());
		$elapsed = microtime(true) - $start;
		
		$this->assertLessThan(0.5, $elapsed, 'A nonblocking acquire must return promptly');
		$limiter->release($lock);
	}
	
	public function testLockFilesAreCreatedOnDemand(): void
	{
		$limiter = new TranscodeLimiter(3, $this->lockDir);
		
		$this->assertEmpty(glob($this->lockDir . '/*'));
		
		$lock = $limiter->acquire();
		$this->assertInstanceOf(TranscodeSlot::class, $lock);
		
		$slots = glob($this->lockDir . '/*');
		$this->assertCount(1, $slots, 'Acquiring should create the lockfile it holds');
		
		$limiter->release($lock);
	}
}
