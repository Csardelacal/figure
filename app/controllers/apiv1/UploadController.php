<?php namespace app\controllers\apiv1;

use app\classes\utils\Animated;
use app\classes\utils\LQIP;
use app\models\FileModel;
use app\models\UploadModel;
use app\services\glide\FigureURLBuilderFactory;
use FFMpeg\Coordinate\TimeCode;
use Psr\Http\Message\ServerRequestInterface;
use spitfire\core\http\URLBuilder as SFURLBuilder;
use spitfire\core\ResponseFactory;
use spitfire\exceptions\user\ApplicationException;
use spitfire\exceptions\user\NotFoundException;
use spitfire\io\stream\Stream;
use spitfire\model\ModelFactory;
use spitfire\mvc\Controller;
use spitfire\storage\DriveDispatcher;

class UploadController extends Controller
{
	
	public function __construct(
		private ServerRequestInterface $request,
		private ModelFactory $db,
		private DriveDispatcher $storage,
		private SFURLBuilder $url,
		private FigureURLBuilderFactory $glideURL
	)
	{
	}
	
	/**
	 * @todo This function is now huge and should be refactored into smaller, more manageable pieces.
	 * @todo Remove the deprecated 'url' field from the upload response.
	 */
	public function upload()
	{
		/**
		 * @var UploadedFileInterface
		 */
		$file = $this->request->getUploadedFiles()['upload'];
		
		# Extract the parts of the filename
		$uploadPathInfo = pathinfo($file->getClientFilename());
		
		#Make a copy of the file to the hard drive
		$filename = sprintf(
			'%s://%s_%s.%s',
			config('storage.writeto'),
			uniqid('', true),
			mb_substr($uploadPathInfo['filename'], 0, 64),
			$uploadPathInfo['extension']
		);
		
		if (mb_strlen($filename) > 255) {
			throw new ApplicationException('Filename invalid: ' . $filename);
		}
		
		/**
		 * The MD5 of the file is relevant for us, since it allows us to quickly scan the database for
		 * duplicates. This is by no means an exhaustive mechanism, but it makes it easy for us to detect
		 * reuploads within the system, which often occur just due to the fact that apps share their
		 * files with another.
		 */
		$tmp = $file->getStream()->getMetadata()['uri'];
		$md5 = md5_file($tmp);
		$mime = mime($tmp);
		
		/**
		 * Check if another file with the same md5 and the same length exists
		 *
		 * @var FileModel
		 */
		$_file = $this->db->from(FileModel::class)->where('md5', $md5)->first();
		
		$stream = $file->getStream();
		
		/**
		 * If the file does not exist, we create it. Please note that duplicates are not used,
		 * so if the file is already present, the system will skip it.
		 */
		if (!$_file) {
			
			$animated = Animated::isAnimated($tmp);
			
			if ($animated) {
				$_tmp = tmpfile();
				
				/**
				 * Generate a poster
				 */
				$poster = sprintf('%s://%s_%s.jpeg', config('storage.writeto'), uniqid('', true), $file->getClientFilename());
				\FFMpeg\FFMpeg::create()->open($tmp)->frame(TimeCode::fromSeconds(0))->save(stream_get_meta_data($_tmp)['uri']);
				$this->storage->writeStream($poster, Stream::fromHandle($_tmp));
				
				/**
				 * Generate the LQIP
				 */
				$meta = stream_get_meta_data($_tmp);
				$lqip = LQIP::generate($meta['uri']);
			}
			else {
				$poster = $filename;
				$lqip = LQIP::generate($tmp);
			}
			
			try {
				/**
				 * Interesting note here. The stream is actually the one pointing to the uploaded file,
				 * since we technically break that with writeStream
				 *
				 * @var Stream
				 */
				$stream = $this->storage->writeStream(
					$filename,
					$stream
				);
				
				$stream->rewind();
				
				/**
				 * @var FileModel
				 */
				$_file = $this->db->create(FileModel::class);
				$_file->setFilename($filename);
				$_file->setMD5($md5);
				$_file->setLength($stream->getSize());
				$_file->setContentType($mime);
				$_file->setAnimated($animated);
				$_file->setPoster($poster);
				$_file->setLQIP($lqip);
				$_file->store();
			}
			catch (\Exception $e) {
				$this->storage->delete($filename);
			}
		}
		
		/**
		 *
		 * @var UploadModel
		 */
		$upload = $this->db->create(UploadModel::class);
		$upload->setFile($_file);
		$upload->initSecret();
		$upload->store();
		
		#Make the link expire in 20 minutes.
		$expires = time() + 1200;
		$salt    = bin2hex(random_bytes(10));
	
		$previewURL = $this->url->to($this->glideURL->image()->getUrl(
			sprintf('%d/%s/%s', $upload->getId(), $expires, $salt), 
			['w' => 700]
		));
	
		return response(
			(new ResponseFactory)->json([
				'id' => $upload->getId(),
				'secret' => $upload->getSecret(),
				'url' => $previewURL,
				'preview' => $previewURL,
				'download' => $this->url->to($this->glideURL->download()->getUrl(
					sprintf('%d/%s/%s', $upload->getId(), $expires, $salt), 
					['w' => 700]
				)),
				'meta' => [
					'animated' => $_file->getAnimated(),
					'contentType' => $_file->getContentType(),
					'md5' => $_file->getMD5(),
					'length' => $_file->getLength()
				],
				'lqip' => $_file->getLQIP()
			]),
			200,
			[
				'Content-type' => [ 'application/json' ],
				'X-Filename' => [ $filename ],
				'X-Checksum' => [ $md5 ]
			]
		);
	}
	
}
