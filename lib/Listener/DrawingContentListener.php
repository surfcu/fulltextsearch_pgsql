<?php

declare(strict_types=1);

namespace OCA\FullTextSearch_PgSql\Listener;

use OCA\FullTextSearch_PgSql\Platform\PostgreSQLPlatform;
use OCA\FullTextSearch_PgSql\Service\ConfigService;
use OCA\FullTextSearch_PgSql\Service\ContentExtractor;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\GenericEvent;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\File;
use OCP\FullTextSearch\Model\IIndexDocument;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Gives drawings content to index.
 *
 * The Files provider (files_fulltextsearch) only reads the bytes of text, PDF, office and
 * zip files; .dxf and .dwg files reach the platform with their name alone. For every file it
 * indexes, it raises Files_FullTextSearch.onFileIndexing, inside its file size limit, so
 * that other apps can add content. This listener adds the file's bytes for drawings, which
 * ContentExtractor then reads like any other file.
 *
 * It does nothing unless this app is the selected search platform, index_drawings is on and,
 * for .dwg files, dwg2dxf is installed, and it respects the provider's per-source settings
 * (local files, external storage, team folders), as the provider does for its own types.
 *
 * @template-implements IEventListener<Event>
 */
class DrawingContentListener implements IEventListener {

	public const SUBJECT = 'Files_FullTextSearch.onFileIndexing';
	private const FILES_APP = 'files_fulltextsearch';
	private const FULLTEXTSEARCH_APP = 'fulltextsearch';

	public function __construct(
		private IAppConfig $appConfig,
		private ConfigService $configService,
		private ContentExtractor $contentExtractor,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof GenericEvent || $event->getSubject() !== self::SUBJECT
			|| !$event->hasArgument('document') || !$event->hasArgument('file')) {
			return;
		}
		$document = $event->getArgument('document');
		$file = $event->getArgument('file');
		if (!$document instanceof IIndexDocument || !$file instanceof File) {
			return;
		}

		$kind = self::drawingKind($file->getName());
		if ($kind === null || $document->getContent() !== '') {
			return;
		}
		if (!$this->platformSelected() || !$this->configService->indexDrawings() || $this->configService->getMaxContentSize() === 0) {
			return;
		}
		if ($kind === 'dwg' && $this->contentExtractor->findDwg2Dxf() === null) {
			return; // indexed by name, as before; the admin panel says dwg2dxf is missing
		}
		if (!$this->sourceIndexable($document->getSource())) {
			return;
		}

		try {
			$bytes = $file->getContent();
		} catch (Throwable $e) {
			// Locked, not permitted or unreadable: the provider gives up on such files too.
			$this->logger->debug('Drawing not read for indexing: ' . $e->getMessage(), ['app' => 'fulltextsearch_pgsql']);
			return;
		}
		if ($bytes !== '') {
			$document->setContent(base64_encode($bytes), IIndexDocument::ENCODED_BASE64);
		}
	}

	/** 'dxf', 'dwg', or null for any other file name. */
	public static function drawingKind(string $name): ?string {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array($extension, ['dxf', 'dwg'], true) ? $extension : null;
	}

	private function platformSelected(): bool {
		try {
			$selected = $this->appConfig->getValueString(self::FULLTEXTSEARCH_APP, 'search_platform', '');
		} catch (Throwable) {
			return false;
		}
		return ltrim($selected, '\\') === PostgreSQLPlatform::class;
	}

	/**
	 * The provider's own rule (its ConfigService::getCurrentIndexOptionStatus()): external
	 * storage is indexed when files_external is 1, every other source when its flag is on.
	 * Local files are on by default, the others off.
	 */
	private function sourceIndexable(string $source): bool {
		if ($source === '') {
			return true;
		}
		try {
			if ($source === 'files_external') {
				return $this->appConfig->getValueInt(self::FILES_APP, $source, 0) === 1;
			}
			return $this->appConfig->getValueBool(self::FILES_APP, $source, $source === 'files_local');
		} catch (Throwable) {
			return false;
		}
	}
}
