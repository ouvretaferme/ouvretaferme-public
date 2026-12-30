<?php
namespace financialYear;

Class FecPdfLib {

	public static function generateAttestation(\structure\Structure $eStructure): string {

		$footer = \financialYear\PdfUi::getFooter();
		$title = new \financialYear\PdfUi()->getName(new FinancialYear(), 'fec-attestation');

		return self::build(\Lime::getUrl().\structure\StructureUi::urlConnected('/financialYear/pdf:attestation', $eStructure).'&', $title, $footer, NULL);

	}

	private static function build(string $url, ?string $title, ?string $footer, ?bool $landscape): string {

		$lock = 'pdf-'.$url;

		return \Cache::redis()->lock(
			$lock,
			function() use($footer, $title, $url, $landscape, $lock) {

				try {

					$url = \Lime::signRemote('accounting', $url);

					$arguments = [
						'url' => $url,
					];

					if($footer !== NULL) {
						$arguments['footer'] = rawurlencode($footer);
					}
					$arguments['header'] = ' ';
					if($title !== NULL) {
						$arguments['title'] = rawurlencode($title);
					}
					if($landscape !== NULL) {
						$arguments['landscape'] = '1';
					}

					return \main\PdfLib::render($arguments);

				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => throw new \FailAction('financialYear\FecPdf::fileLocked'),
			\main\MainSetting::PDF_LOCK_TIMEOUT
		);

	}


}
