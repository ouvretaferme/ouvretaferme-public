<?php
namespace selling;

class PdfLib extends PdfCrud {

	public static function getOne(Sale $eSale, string $type): Pdf {

		return Pdf::model()
			->select(Pdf::getSelection())
			->whereSale($eSale)
			->whereType($type)
			->sort(['version' => SORT_DESC])
			->get();

	}

	public static function getBySale(Sale $eSale): \Collection {

		return Pdf::model()
			->select(Pdf::getSelection())
			->whereSale($eSale)
			->sort(['version' => SORT_DESC])
			->getCollection(NULL, NULL, ['type', NULL]);

	}

	public static function getContent(Pdf $ePdf): ?string {

		if(
			Pdf::model()
			->select([
				'content' => ['hash']
			])
			->get($ePdf) and
			$ePdf['content']->notEmpty() and
			$ePdf['content']['hash']
		) {
			return self::getContentByPdf($ePdf['content']);
		} else {
			return NULL;
		}

	}

	public static function getContentByInvoice(Invoice $eInvoice): ?string {

		// Un élément vide passé à get() ne borne pas la lecture : elle rendrait la première ligne de la table, le
		// document d'une autre structure
		if($eInvoice['content']->empty()) {
			return NULL;
		}

		PdfContent::model()
			->select('hash')
			->get($eInvoice['content']);

		return self::getContentByPdf($eInvoice['content']);

	}

	public static function getContentByPdf(PdfContent $ePdfContent): ?string {

		return file_get_contents(self::getPathByPdf($ePdfContent));

	}

	/**
	 * Le PDF à joindre à un e-mail, ou NULL quand son fichier manque au stockage ou ne porte rien. L'envoi le lit avant
	 * de marquer le document envoyé : un fichier absent ferait partir une pièce jointe de 0 octet, et le document
	 * envoyé ne se renverrait plus. `is_file()` d'abord, comme `InvoiceLib::buildZip()` : un avertissement de
	 * `file_get_contents()` s'écrirait dans la réponse ajax en dev, à la place du refus.
	 */
	public static function getAttachmentByPdf(PdfContent $ePdfContent): ?string {

		$path = self::getPathByPdf($ePdfContent);

		if(is_file($path) === FALSE) {
			return NULL;
		}

		$content = file_get_contents($path);

		return ($content === FALSE or $content === '') ? NULL : $content;

	}

	private static function getPathByPdf(PdfContent $ePdfContent): string {
		return \storage\DriverLib::directory().'/'.new \media\PdfContentUi()->getBasenameByHash($ePdfContent['hash']);
	}

	/**
	 * La porte de l'envoi d'un document : `emailedAt` se pose sur un document que personne n'a encore envoyé. Deux envois
	 * partis ensemble l'ont tous deux lu vide, et seul le premier change la ligne. Rend FALSE pour le second.
	 */
	public static function updateEmailed(Pdf $e): bool {

		return Pdf::model()
			->whereEmailedAt(NULL)
			->update($e, [
				'emailedAt' => new \Sql('NOW()')
			]) > 0;

	}

	public static function sendEmailBySale(\structure\Structure $eStructure, Sale $eSale, string $type): void {

		$eStructure->expects([
			'name',
		]);

		if(\structure\StructureLib::checkInstalled($eStructure) === FALSE) {
			return;
		}

		$eSale->expects([
			'customer' => [
				'email',
				'user'
			]
		]);

		$eCustomer = $eSale['customer'];

		if(in_array($type, [Pdf::DELIVERY_NOTE, Pdf::ORDER_FORM]) === FALSE) {
			throw new \Exception('Invalid type');
		}

		\main\MailLib::checkOpen();

		$customerEmails = $eCustomer->getDocumentEmails($type);

		if($customerEmails === []) {
			Pdf::fail('noCustomerEmail');
			return;
		}

		$ePdf = Pdf::model()
			->select(Pdf::getSelection())
			->select([
				'content' => ['hash']
			])
			->whereSale($eSale)
			->whereType($type)
			->whereContent('!=', NULL)
			->whereEmailedAt(NULL)
			->sort([
				'version' => SORT_DESC
			])
			->get();

		if($ePdf->empty()) {
			Pdf::fail('fileEmpty');
			return;
		}

		if($ePdf['emailedAt'] !== NULL) {
			Pdf::fail('fileAlreadySent');
			return;
		}

		$pdf = self::getAttachmentByPdf($ePdf['content']);

		if($pdf === NULL) {
			Pdf::fail('fileMissing', [$type]);
			return;
		}

		if(
			$ePdf->acceptSend() === FALSE or
			self::updateEmailed($ePdf) === FALSE
		) {
			Pdf::fail('fileAlreadySent');
			return;
		}

		switch($type) {

			case Pdf::ORDER_FORM :

				$template = NULL;

				if($eSale['type'] === Sale::PRO) {
					$customize = \mail\Customize::SALE_ORDER_FORM_PRO;
					$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, \mail\Customize::SALE_ORDER_FORM_PRO);
				}

				if($template === NULL) {
					$customize = \mail\Customize::SALE_ORDER_FORM_PRIVATE;
					$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, \mail\Customize::SALE_ORDER_FORM_PRIVATE);
				}

				$content = new PdfUi()->getOrderFormMail($eStructure, $eSale, $customize, $template);
				break;

			case Pdf::DELIVERY_NOTE :

				$template = NULL;

				if($eSale['type'] === Sale::PRO) {
					$customize = \mail\Customize::SALE_DELIVERY_NOTE_PRO;
					$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, \mail\Customize::SALE_DELIVERY_NOTE_PRO);
				}

				if($template === NULL) {
					$customize = \mail\Customize::SALE_DELIVERY_NOTE_PRIVATE;
					$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, \mail\Customize::SALE_DELIVERY_NOTE_PRIVATE);
				}

				$content = new PdfUi()->getDeliveryNoteMail($eStructure, $eSale, $customize, $template);
				break;

		}

		$bcc = $eStructure->conf(Configuration::class)['documentCopy'] ? $eStructure['legalEmail'] : NULL;

		// Un message par adresse, pour qu'aucun destinataire ne voie les autres ; la copie cachée part avec le premier
		foreach($customerEmails as $position => $customerEmail) {

			$libSend = new \mail\SendLib();

			if($position === 0 and $bcc !== NULL) {
				$libSend->setBcc($bcc);
			}

			$libSend
				->setStructure($eStructure)
				->setCustomer($eCustomer)
				->setFromName($eStructure['name'])
				->setTo($customerEmail)
				->setReplyTo($eStructure['legalEmail'])
				->setContent(...$content)
				->addAttachment($pdf, $ePdf['name'].'.pdf', 'application/pdf')
				->send();

		}

	}

	/**
	 * `$bcc` remplace la copie que la structure se garde (`documentCopy`) : le courrier n'en porte qu'une.
	 */
	public static function sendEmailByInvoice(\structure\Structure $eStructure, Invoice $eInvoice, ?string $bcc = NULL): void {

		$eStructure->expects([
			'name',
		]);

		if(\structure\StructureLib::checkInstalled($eStructure) === FALSE) {
			return;
		}

		$eInvoice->expects([
			'customer' => ['email']
		]);

		$eCustomer = $eInvoice['customer'];
		$customerEmails = $eCustomer->getDocumentEmails(Pdf::INVOICE);

		if($customerEmails === []) {
			Pdf::fail('noCustomerEmail');
			return;
		}

		$ePdfContent = $eInvoice['content'];

		if(PdfContent::model()
			->select('hash')
			->get($ePdfContent) === FALSE) {
			Invoice::fail('fileEmpty');
			return;
		}

		if($eInvoice->acceptSendEmail() === FALSE) {
			Invoice::fail('fileAlreadySent');
			return;
		}

		\main\MailLib::checkOpen();

		$pdf = self::getAttachmentByPdf($ePdfContent);

		// Le geste qui lève le refus est de régénérer la facture, que seule une facture modifiable permet. Le refus ne
		// porte que le numéro : le passage des commissions SumUp journalise les arguments de ses refus
		if($pdf === NULL) {
			Invoice::fail($eInvoice->acceptRegenerate() ? 'fileMissing' : 'fileMissingLocked', [$eInvoice['number']]);
			return;
		}

		$cSale = SaleLib::getByInvoice($eInvoice);

		if(InvoiceLib::updateEmailed($eInvoice) === FALSE) {
			Invoice::fail('fileAlreadySent');
			return;
		}

		$template = NULL;
		$customize = NULL;

		if($eInvoice['taxes'] === Invoice::EXCLUDING) {
			$customize = \mail\Customize::SALE_INVOICE_PRO;
			$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, $customize);
		}

		if($template === NULL) {
			$customize = \mail\Customize::SALE_INVOICE_PRIVATE;
			$template = \mail\CustomizeLib::getTemplateByStructure($eStructure, $customize);
		}

		// Seule la facture d'un abonnement a des avoirs à part, que son montant ne compte pas : aucune requête pour les autres
		if(
			$cSale->count() === 1 and
			$cSale->first()->isPassSubscription()
		) {
			InvoiceLib::fillPaymentStatusShown(new \Collection([$eInvoice['id'] => $eInvoice]));
		}

		$content = new PdfUi()->getInvoiceMail($eStructure, $eInvoice, $cSale, $customize, $template);

		if($bcc === NULL and $eStructure->conf(Configuration::class)['documentCopy']) {
			$bcc = $eStructure['legalEmail'];
		}

		HistoryLib::createByElement($eInvoice, 'invoice-delivered');

		// Un message par adresse, pour qu'aucun destinataire ne voie les autres ; la copie cachée part avec le premier
		foreach($customerEmails as $position => $customerEmail) {

			$libSend = new \mail\SendLib();

			if($position === 0 and $bcc !== NULL) {
				$libSend->setBcc($bcc);
			}

			$libSend
				->setStructure($eStructure)
				->setCustomer($eCustomer)
				->setFromName($eStructure['name'])
				->setTo($customerEmail)
				->setReplyTo($eStructure['legalEmail'])
				->setContent(...$content)
				->addAttachment($pdf, $eInvoice['number'].'.pdf', 'application/pdf')
				->send();

		}

	}

	/**
	 * Produire un document commercial pour une vente : les conditions à réunir, les propriétés propres
	 * au document et leurs valeurs par défaut, puis le PDF lui-même. Partagé par le formulaire web
	 * (sale.p.php, doGenerateDocument) et par l'API, qui n'ont plus qu'à fournir la saisie.
	 *
	 * Les refus passent par Fail::log() et non par une exception : l'appelant les récupère dans son
	 * FailWatch, et chaque couche en fait ce qu'elle sait faire — un bandeau côté web, un 400 côté API.
	 *
	 * $l porte l'origine de la saisie : sous une clé d'API, un texte sans balise est refusé au lieu d'être vidé.
	 */
	public static function generateBusinessFromInput(string $type, Sale $eSale, array $input, \PropertyList $l = new \PropertyList()): Pdf {

		$eSale->expects(['items', 'type', 'structure', 'deliveredAt', 'preparationStatus']);

		$eStructure = $eSale['structure'];

		if($eSale['items'] === 0) {
			Pdf::fail('emptySale');
			return new Pdf();
		}

		if($eSale->acceptDocumentTarget() === FALSE) {
			\structure\Structure::fail('disabled');
			return new Pdf();
		}

		$accept = match($type) {
			Pdf::DELIVERY_NOTE => $eSale->acceptGenerateDeliveryNote(),
			Pdf::ORDER_FORM => $eSale->acceptGenerateOrderForm()
		};

		if($accept === FALSE) {
			Sale::fail(match($type) {
				Pdf::DELIVERY_NOTE => 'generateDeliveryNote',
				Pdf::ORDER_FORM => 'generateOrderForm'
			});
			return new Pdf();
		}

		$eStructure->validateLegalInfo();

		$properties = match($type) {
			Pdf::DELIVERY_NOTE => ['deliveryNoteDate', 'deliveryNoteHeader', 'deliveryNoteFooter'],
			Pdf::ORDER_FORM => ['orderFormValidUntil', 'orderFormPaymentCondition', 'orderFormHeader', 'orderFormFooter']
		};

		$defaults = match($type) {
			Pdf::DELIVERY_NOTE => [
				'deliveryNoteDate' => $eSale['deliveredAt'],
				'deliveryNoteHeader' => $eStructure->conf(Configuration::class)['deliveryNoteHeader'],
				'deliveryNoteFooter' => $eStructure->conf(Configuration::class)['deliveryNoteFooter']
			],
			Pdf::ORDER_FORM => [
				'orderFormValidUntil' => $eSale['orderFormValidUntil'],
				'orderFormPaymentCondition' => $eStructure->conf(Configuration::class)['orderFormPaymentCondition'],
				'orderFormHeader' => $eStructure->conf(Configuration::class)['orderFormHeader'],
				'orderFormFooter' => $eStructure->conf(Configuration::class)['orderFormFooter']
			]
		};

		// Un bon de livraison porte toujours une date (`deliveryNoteDate.check`) : nulle, elle vaut absente et prend celle
		// de la livraison, là où une valeur nulle de l'en-tête ou du pied veut dire « sans »
		if(($input['deliveryNoteDate'] ?? NULL) === NULL) {
			unset($input['deliveryNoteDate']);
		}

		$fw = new \FailWatch();

		$eSale->build($properties, $input + $defaults, $l);

		if($fw->ko()) {
			return new Pdf();
		}

		Sale::model()
			->select($properties)
			->update($eSale);

		return self::generateBusiness($type, $eSale);

	}

	/**
	 * Le numéro de TVA que le document imprime, celui d'une structure redevable. Il s'imprime aussi sur un document sans TVA :
	 * une facture en autoliquidation le doit (CGI, ann. II, art. 242 nonies A, I-4°).
	 */
	public static function fillVatNumber(Invoice|Sale $e): void {

		$vatNumber = $e['structure']->conf()['vatNumber'];

		$e['structureVatNumber'] = ($vatNumber !== NULL and $e->isVatLiable()) ? $vatNumber : NULL;

	}

	public static function generateBusiness(string $type, Sale $eSale): Pdf {

		Pdf::model()->beginTransaction();

			$ePdf = new Pdf([
				'type' => $type,
				'sale' => $eSale,
				'crc32' => $eSale['crc32'],
				'structure' => $eSale['structure'],
				'createdAt' => Pdf::model()->now() // Besoin de la date pour pouvoir envoyer le PDF par e-mail dans la foulée
			]);

			switch($type) {

				case Pdf::DELIVERY_NOTE :
					$ePdf['name'] = $eSale->getDeliveryNote($eSale['structure']);
					break;

				case Pdf::ORDER_FORM :

					// La vente se verrouille avant de compter ses bons de commande, que rien ne rend uniques par version :
					// deux générations simultanées liraient le même maximum et porteraient la même version et le même nom
					Sale::model()
						->select('id')
						->whereId($eSale)
						->getForUpdate();

					$ePdf['name'] = $eSale->getOrderForm($eSale['structure']);
					$ePdf['version'] = Pdf::model()
						->whereSale($eSale)
						->whereType(Pdf::ORDER_FORM)
						->getValue(new \Sql('MAX(version)', 'int')) + 1;

					if($ePdf['version'] > 1) {

						$ePdf['name'] .= '-'.$ePdf['version'];

					}
					break;

			}

			Pdf::model()->insert($ePdf);

		Pdf::model()->commit();

		// Chrome lit le document par son id depuis une autre connexion, donc la ligne est validée avant le
		// rendu : un rendu ou un stockage qui échoue la retire, sans quoi la vente garderait un document
		// sans contenu, affiché comme expiré, et le bon de livraison précédent ne se remplace qu'une fois
		// le nouveau stocké
		try {
			$ePdfContent = self::generateDocument(
				self::build('/selling/pdf:getDocument?id='.$ePdf['id'].'&type='.$type)
			);
		} catch(\Throwable $e) {
			Pdf::model()->delete($ePdf);
			throw $e;
		}

		Pdf::model()->beginTransaction();

			// Un bon de livraison ne remplace que les précédents, d'un identifiant plus petit. Deux générations croisées
			// s'effaceraient sinon l'une l'autre et laisseraient la vente sans bon ; la plus ancienne, effacée par la
			// plus récente pendant son rendu, ne trouve plus sa ligne et retire son contenu
			if($type === Pdf::DELIVERY_NOTE) {

				Pdf::model()
					->whereSale($eSale)
					->whereType(Pdf::DELIVERY_NOTE)
					->whereId('<', $ePdf['id'])
					->delete();

			}

			$affected = Pdf::model()->update($ePdf, [
				'content' => $ePdfContent
			]);

			if($affected === 0) {
				self::deleteContent($ePdfContent);
			}

		Pdf::model()->commit();

		return $ePdf;

	}

	public static function generateDocument($content): PdfContent {

		$ePdfContent = new PdfContent();
		PdfContent::model()->insert($ePdfContent);

		$hash = NULL;
		new \media\PdfContentLib()->send($ePdfContent, $hash, $content, 'pdf');

		return $ePdfContent;

	}

	public static function buildLabels(\structure\Structure $eStructure, \Collection $cSale, string $filename): string {

		$queryString = implode('&', $cSale->makeArray(fn($eSale) => 'sales[]='.$eSale['id'])).'&filename='.$filename;

		return self::build('/selling/pdf:getLabels?id='.$eStructure['id'].'&'.$queryString);

	}

	/**
	 * Le corps vit dans `\main\PdfLib::build()`, que les packages publiés appellent sans passer par
	 * `selling`, fermé.
	 */
	public static function build($url, ?string $filename = NULL, ?string $width = NULL, ?string $footer = NULL): ?string {
		return \main\PdfLib::build($url, $filename, $width, $footer);
	}

	public static function delete(Pdf $e): void {

		$e->expects(['structure', 'type', 'content']);

		if($e['type'] === Pdf::INVOICE) {
			throw new \Exception('Can not use for invoices');
		}

		Pdf::model()->beginTransaction();

			if($e['content']->notEmpty()) {
				self::deleteContent($e['content']);
			}

			Pdf::model()->delete($e);

		Pdf::model()->commit();

	}

	/**
	 * Les documents d'une vente, un par un : le contenu supprimé avec chacun libère son fichier, que le ménage des
	 * médias garde tant qu'un contenu le nomme.
	 */
	public static function deleteBySale(Sale $eSale): void {

		$cPdf = Pdf::model()
			->select(['id', 'structure', 'type', 'content'])
			->whereSale($eSale)
			->getCollection();

		foreach($cPdf as $ePdf) {
			self::delete($ePdf);
		}

	}

	private static function deleteContent(PdfContent $ePdfContent): void {
		PdfContent::model()->delete($ePdfContent);
	}

}
?>
