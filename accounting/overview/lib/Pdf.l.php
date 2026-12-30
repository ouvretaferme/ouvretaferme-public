<?php
namespace overview;

Class PdfLib {

	public static function getContentByPdf(\financialYear\PdfContent $ePdfContent): ?string {

		$path = \storage\DriverLib::directory().'/'.new \media\FinancialYearPdfUi()->getBasenameByHash($ePdfContent['hash']);

		if(is_file($path) === FALSE) {
			return NULL;
		}

		return file_get_contents($path);

	}

	/**
	 * `$isolated` pour une page qui imprime un contenu écrit par un tiers : le générateur n'y suit aucune
	 * navigation après la première (`main/main/nodejs/pdf.js`).
	 */
	public static function build(string $url, ?string $title, ?string $footer, ?bool $landscape, ?string $header = NULL, bool $isolated = FALSE): string {

		$lock = 'pdf-'.$url;

		return \Cache::redis()->lock(
			$lock,
			function() use($footer, $title, $url, $landscape, $header, $isolated, $lock) {

				try {

					$url = \Lime::signRemote('accounting', $url);

					$arguments = [
						'url' => $url,
					];

					if($footer !== NULL) {
						$arguments['footer'] = rawurlencode($footer);
					}
					$arguments['header'] = ($header === NULL) ? ' ' : rawurlencode($header);
					if($title !== NULL) {
						$arguments['title'] = rawurlencode($title);
					}
					if($landscape !== NULL) {
						$arguments['landscape'] = '1';
					}
					if($isolated) {
						$arguments['isolated'] = '1';
					}

					return \main\PdfLib::render($arguments);

				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => throw new \FailAction('overview\Pdf::fileLocked'),
			\main\MainSetting::PDF_LOCK_TIMEOUT
		);

	}

	public static function generate(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, string $type): \financialYear\Pdf {

		// Le rendu peut échouer : rien ne s'écrit avant d'avoir le document en main, sinon l'ancien aurait disparu et le
		// nouveau resterait en base sans fichier
		$content = self::generateDocument($eStructure, $eFinancialYear, $type);

		$ePdfContent = new \financialYear\PdfContent();
		\financialYear\PdfContentLib::create($ePdfContent);

		$hash = NULL;
		new \media\FinancialYearPdfLib()->send($ePdfContent, $hash, $content, 'pdf');

		$ePdf = new \financialYear\Pdf([
			'name' => new \financialYear\PdfUi()->getName($eFinancialYear, $type),
			'type' => $type,
			'financialYear' => $eFinancialYear,
			'content' => $ePdfContent,
			'createdAt' => \financialYear\Pdf::model()->now()
		]);

		\financialYear\Pdf::model()->beginTransaction();

			\financialYear\Pdf::model()
				->whereFinancialYear($eFinancialYear)
				->whereType($type)
				->delete();

			\financialYear\Pdf::model()->insert($ePdf);

		\financialYear\Pdf::model()->commit();

		return $ePdf;

	}

	public static function generateDocument(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, string $type): string {

		// Pour le bilan d'ouverture on récupère le bilan de clôture de l'exercice précédent.
		$eStructure['eFinancialYear'] = $eFinancialYear;

		$document = match(\financialYear\Document::getKind($type)) {
			\financialYear\DocumentLib::CLOSING_PROVISIONAL => '/overview/pdf/balanceSheet',
			\financialYear\DocumentLib::OPENING => '/overview/pdf/balanceSheet',
			\financialYear\DocumentLib::OPENING_DETAILED => '/overview/pdf/balanceSheet',
			\financialYear\DocumentLib::CLOSING => '/overview/pdf/balanceSheet',
			\financialYear\DocumentLib::CLOSING_DETAILED => '/overview/pdf/balanceSheet',
			\financialYear\DocumentLib::INCOME_STATEMENT => '/overview/pdf/incomeStatement',
			\financialYear\DocumentLib::INCOME_STATEMENT_DETAILED => '/overview/pdf/incomeStatement',
			\financialYear\DocumentLib::ANCILLARY_RESULT => '/overview/pdf/ancillaryResult',
			\financialYear\DocumentLib::SIG => '/overview/pdf/sig',
			\financialYear\DocumentLib::MANAGEMENT_FILE => '/overview/pdf/managementFile',
			\financialYear\DocumentLib::ASSET_AMORTIZATION => '/asset/pdf:amortization',
			\financialYear\DocumentLib::ASSET_ACQUISITION => '/asset/pdf:acquisition',
			\financialYear\DocumentLib::ASSET_PROJECTION => '/asset/pdf:projection',
			\financialYear\DocumentLib::BALANCE => '/journal/pdf:balance',
			\financialYear\DocumentLib::BALANCE_DETAILED => '/journal/pdf:balance',
			\financialYear\DocumentLib::BOOK => '/journal/pdf/book',
			\financialYear\DocumentLib::THIRD_PARTY => '/journal/pdf/thirdParty',
			\financialYear\DocumentLib::INCOME_BOOK => '/journal/pdf/incomeBook',
			\financialYear\DocumentLib::PURCHASE_BOOK => '/journal/pdf/purchaseBook',
			default => throw new \Exception('Unknown document type'),
		};

		$footer = \financialYear\PdfUi::getFooter();
		$isTemporary = match(\financialYear\Document::getKind($type)) {
			\financialYear\DocumentLib::INCOME_BOOK, \financialYear\DocumentLib::PURCHASE_BOOK => \journal\IncomeBookLib::isProvisional(\financialYear\Document::getYear($type)),
			default => ($eFinancialYear->isClosed() === FALSE),
		};
		$isMicroEntreprise = match(\financialYear\Document::getKind($type)) {
			\financialYear\DocumentLib::PURCHASE_BOOK => \journal\PurchaseBookLib::isMicroEntreprise(\financialYear\Document::getYear($type)),
			default => FALSE,
		};
		$title = new \financialYear\PdfUi()->getTitle($type, $isTemporary, $isMicroEntreprise);

		// Tous les documents sont en portrait : une liasse comptable se range et se
		// feuillette d'un seul geste, et deux orientations obligent à tourner la pile
		// à chaque changement de document.
		$landscape = NULL;

		$more = [];
		foreach(['accountLabel', 'thirdParty', 'lettering', 'date', 'side', 'view', 'settled', 'lettered'] as $filter) {
			if(get_exists($filter)) {
				$more[$filter] = GET($filter);
			}
		}
		if(get_exists('precision')) {
			$more['precision'] = GET('precision', 'int');
		}

		// La page rendue s'authentifie par sa seule clé distante : une valeur concaténée telle
		// quelle y ajouterait un second structure=, que PHP retient à la place du premier
		$arguments = self::getDocumentArguments($eStructure, $eFinancialYear, $type, $more);

		$url = \Lime::getUrl().\structure\StructureUi::urlConnected($document).'&'.http_build_query($arguments);

		return self::build($url, $title, $footer, $landscape);

	}

	/**
	 * Les arguments que la signature de l'adresse couvre. Personne n'est connecté sur la route signée, le droit de
	 * lire les emprunts y voyage donc dans les arguments : un document généré par la file, où aucun membre n'est en
	 * ligne, sort sans l'état des emprunts.
	 */
	public static function getDocumentArguments(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, string $type, array $more): array {

		// `canRead()` lit la structure connectée : le droit ne voyage que s'il est celui de la structure que l'adresse signe
		if(
			\financialYear\Document::getKind($type) === \financialYear\DocumentLib::MANAGEMENT_FILE and
			\structure\Structure::isConnected($eStructure) and
			new \loan\Loan()->canRead()
		) {
			$more['loans'] = 1;
		}

		return [
			'structure' => $eStructure['id'],
			'financialYear' => $eFinancialYear['id'],
			'type' => $type
		] + $more;

	}
}
