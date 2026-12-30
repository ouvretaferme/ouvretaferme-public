<?php
namespace selling;

/**
 * Une vente encaissée à la caisse : selling\Sale de profil SALE_MARKET, rattachée à son marché par
 * marketParent. Elle naît vide et anonyme (MarketLib::createFromMarket()), se remplit ligne à ligne,
 * puis passe à payée — c'est ce passage, et lui seul, qui la fait entrer dans les totaux du marché.
 *
 * Ses lignes ne portent pas un produit du catalogue mais un article du marché, par Item.parent : le
 * prix affiché à l'étal est celui de l'article, le caissier ne saisit qu'une quantité.
 *
 * Cette ressource déclare sa propre sortie de selling\Sale, départagée des deux autres par le profil,
 * cf le commentaire de Market_0_1betaApi.
 */
class MarketSale_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'commercialisation';
	public string $scopeUsage = 'market';

	// Un groupe lit sans écrire les ventes et la caisse : l'inscription à une formation écrit seule la vente de la place (`ApiData::validateCommunityWrite()`)
	const COMMUNITY_WRITE = FALSE;

	public function __construct() {

		/**
		 * Pas de liste à plat : une vente de caisse n'existe pas hors d'un marché, et market/{id}/salesList
		 * la rend là où elle a un sens.
		 */
		$this->read('marketSale/{id}');
		$this->delete('marketSale/{id}');

		$this->listBy('marketSale/{id}/itemsList', fn(\ApiData $data) => new ItemModel()
			->select(['cItemIngredient' => ItemLib::delegateByIngredientOf()])
			->whereStructure($data->eStructure)
			->whereSale($data->e)
			->whereIngredientOf(NULL));

		/**
		 * Ouvrir un panier. Il naît vide et anonyme : MarketLib::createFromMarket() reprend du marché la date,
		 * le type et la TVA, et pose le mode de règlement par défaut de la structure.
		 *
		 * Un appareil qui encaisse hors ligne envoie au contraire une vente finie, en entier : sa clé (`key`), le
		 * nombre de ventes qu'il garde en attente (`pending`), le numéro de la vente sur l'appareil
		 * (`marketSequence`, compté par marché), le maillon de sa chaîne locale (`marketChainHash`), l'heure de la
		 * vente (`soldAt`), l'heure où elle a été commencée (`createdAt`, facultative, qui la nomme), la
		 * remise (`discountPercent` en entier, `discountValue` en centimes), l'arrondi de caisse
		 * (`round`), le client s'il y en a un (`customer`), de 1 à 100 lignes (`items`) et de 1 à 10 règlements
		 * (`payments`), et le sceau de la vente (`marketSeal`). Le client est absent pour une vente sans client, jamais
		 * null. Un client désactivé, supprimé ou qui n'est pas un particulier fait enregistrer la vente sans client ;
		 * un client absorbé par une fusion, sous le client conservé. Chaque ligne cite un article du marché (`parent`)
		 * une seule fois, la valeur que la caisse déduit (`locked`), la quantité, le prix unitaire, le prix unitaire
		 * avant remise et le conditionnement en dix-millièmes, le montant en centimes. Chaque règlement cite un moyen
		 * (`method`) et un montant en centimes. Tous ces nombres sont des entiers json : une chaîne ou un décimal est
		 * refusé en 400, comme un envoi avec clé sans ligne ou sans règlement. Le sceau est le HMAC-SHA256, sous le
		 * secret de la prise de service, de la forme scellée de la vente (MarketDeviceLib::getCanonical()). La vente
		 * s'écrit livrée et réglée au jour de sa vente, au nom de celui qui a pris le service. Rejoué, le même envoi
		 * rend la vente déjà créée avec un code 200 au lieu de 201, sans rien créer. Un champ d'appareil sans `key`
		 * est refusé.
		 *
		 * L'appareil envoie sous un service pris sur ce marché (`POST marketDevice`), avec un secret, par le jeton
		 * qui l'a pris : sans service ou sans secret, l'envoi est refusé en 412, et sous un autre jeton en 403. Un
		 * envoi qui ne peut pas devenir une vente est mis de côté entier et signé, hors des totaux, et la route
		 * répond 202 avec la ligne gardée et son motif : sceau faux, numéro déjà reçu sous un autre sceau, marché qui
		 * ne vend plus (clos, terminé, facturé ou annulé), service rendu, article qui n'est pas du marché, moyen de
		 * règlement supprimé, ou calcul du serveur qui ne rend pas celui de l'appareil au centime. Le même envoi
		 * renvoyé rend la même ligne. Au plafond des envois mis de côté, il est refusé en 412 et reste dans
		 * l'appareil.
		 *
		 * Les réponses 200, 201 et 202 portent `selling`, vrai tant que le marché vend, lu après l'écriture : un poste
		 * apprend ainsi la clôture faite depuis un autre appareil.
		 *
		 * Une vente que le téléphone avait déclarée sans pouvoir la sceller (`POST marketSaleUnsealed`) et qu'il envoie
		 * de nouveau sous un poste cite sa clé (`unsealedKey`, facultative, de la même forme que `key` sur
		 * `POST marketSaleUnsealed`, sinon 400). La vente reçue ajoute au marché la vente déclarée en attente, sur ce
		 * marché et au nom de la même personne, et la vente mise de côté la laisse hors du marché. Une vente déclarée
		 * déjà ajoutée au marché ou laissée en dehors fait mettre la vente reçue de côté, sous le motif
		 * `unsealed-done`, pour qu'elle ne compte pas deux fois. Une clé inconnue, ou déclarée sur un autre marché ou par
		 * une autre personne, laisse la vente être reçue comme sans clé.
		 *
		 * Une vente payée s'annule par un avoir et se corrige par un avoir suivi d'une vente neuve, comme à la caisse du
		 * site : ce sont deux ventes de la même forme, que le même service scelle et numérote dans sa file. L'avoir porte
		 * `corrects`, le numéro et le sceau de la vente, et l'exact opposé de ce qu'elle porte aujourd'hui, que
		 * `GET marketSale/{id}` rend sous `correction`. La vente neuve porte `creditNote`, le numéro et le sceau de l'avoir,
		 * et n'entre dans le marché qu'après lui. Un avoir que le serveur refuse est mis de côté, sous le motif
		 * `correction-refused` ou `after-close`, et la vente qu'il voulait annuler compte toujours : l'argent ne se rend au
		 * client qu'après un 201, ou un 200 au renvoi. Ces deux champs ne vont pas avec `unsealedKey`.
		 *
		 * Un règlement en cagnotte débite celle du client, sous zéro quand son solde ne suffit pas, comme à la caisse du site :
		 * le vendeur lit le solde avant (`GET customer/{id}`). L'avoir la recrédite. Hors de l'application de
		 * Ouvretaferme, sous une clé personnelle ou le jeton d'une application tierce, une vente réglée par la cagnotte
		 * est mise de côté, sous le motif `wallet-refused`, et son avoir aussi.
		 *
		 * L'appareil qui a déjà imprimé le ticket de la vente joint l'acte à l'envoi (`ticketSeal`, le même que celui de
		 * `PATCH marketDevice/{id}/ticket`). Il ne se lit qu'une fois la vente reçue ou mise de côté, et ne change ni l'un ni
		 * l'autre (MarketLib::ticketFromMarketDeviceSent()). La réponse dit alors sous `ticket` s'il est pris : faux,
		 * l'appareil le renvoie seul par l'autre route.
		 */
		$this->requestPost('marketSale', [], function(\ApiData $data) {

			$this->validateCreateReadOnly($data);

			$eMarket = $this->getMarketPosted($data);

			$fw = new \FailWatch();

			MarketDevice_0_1betaApi::writeOrRetry(function() use($data, $eMarket) {
				$data->e = MarketLib::createFromMarket($eMarket, $data->body, $data->eAccessToken['user'], acceptWallet: $data->eAccessToken->isOfficial(), acceptDeviceEngaged: TRUE, acceptDeclared: TRUE);
			});

			$fw->validate(onKo: function(\FailWatch $fw) {

				if($fw->has('Sale::canNotSell')) {
					throw new \ApiException('Market is not selling', 'market_not_selling', 412);
				}

				if($fw->has('Sale::market.write')) {
					throw new \ApiException('A school can not sell', 'market_school', 412);
				}

				if($fw->has('MarketDevice::service.required')) {
					throw new \ApiException('No service taken by this device on this market', 'market_device_no_service', 412);
				}

				if($fw->has('MarketDevice::unsealed')) {
					throw new \ApiException('This service has no secret, take a new one with a secret', 'market_device_unsealed', 412);
				}

				if($fw->has('MarketDevice::owner')) {
					throw new \ApiException('This service has been taken by another user', 'market_device_not_owner', 403);
				}

				if($fw->has('MarketDeviceSetAside::limitReached')) {
					throw new \ApiException('Too many sales set aside, keep this one on the device', 'market_device_set_aside_limit', 412);
				}

				// Pas un 400 : l'envoi est juste, c'est une autre écriture qui a pris la place, et il se renvoie tel quel
				if($fw->has('Sale::market.create') or $fw->has('Sale::market.createOnline')) {
					throw new \ApiException('Sale not created, send it again', 'market_sale_not_created', 409);
				}

				throw new \ResourceApiException($fw);

			});

			// L'acte joint ne se lit qu'une fois l'envoi jugé, pour qu'il ne puisse pas en changer le verdict
			if(($data->body['ticketSeal'] ?? NULL) !== NULL) {

				$data->push('ticket', MarketLib::ticketFromMarketDeviceSent(
					$data->e,
					MarketDeviceLib::getSendVerdict($fw, $data->e),
					MarketDeviceLib::getByKey($eMarket, $data->body['key'], $data->eAccessToken['user']),
					$data->body
				));

			}

			// Le marché relu après l'écriture : une clôture faite depuis un autre appareil pendant l'envoi s'y lit, et le poste
			// cesse de vendre sans attendre que sa vente suivante parte de côté
			$selling = new SaleModel()
				->select(['profile', 'preparationStatus'])
				->whereId($eMarket['id'])
				->get()
				->isMarketSelling();

			// Reçu sans être une vente : 202 dit à l'appareil que la vente est gardée entière hors des totaux
			if($data->e->exists() === FALSE) {

				$eMarketDeviceSetAside = $data->e['eMarketDeviceSetAside'];

				$data->httpCode = 202;
				$data->push('setAside', [
					'id' => $eMarketDeviceSetAside['id'],
					'reason' => $eMarketDeviceSetAside['reason'],
					'marketSequence' => $eMarketDeviceSetAside['sequence'],
				]);
				$data->push('selling', $selling);

				return;

			}

			if($data->e['replayed']) {
				$data->httpCode = 200;
			} else {
				$data->httpCode = 201;
			}
			$data->set('id', $data->e['id']);

			$data->pushObject(NULL, $this->getById($data));
			$data->push('selling', $selling);

		});

		/**
		 * Mettre en paiement différé une vente que l'appareil n'a pas encaissée, envoyée sur le moment par le vendeur et
		 * hors de sa file, comme le fait « Envoyer non payée » du poste de caisse (`doSendNotPaid`,
		 * commercialisation/selling/page/marketDevice.p.php, `MarketLib::createNotPaidFromMarketDevice()`). En un seul
		 * appel, la vente naît sur le marché et en sort : livrée, sans règlement, au nom de son client, hors des totaux
		 * du marché, sans numéro ni sceau, et créée au nom de la personne du jeton.
		 *
		 * Le corps porte le marché (`market`), la clé du service que la personne du jeton a pris sur ce marché (`key`),
		 * le client (`customer`, un particulier actif de la structure), l'heure où la vente a été commencée
		 * (`createdAt`, facultative), la remise (`discountPercent` en entier, `discountValue` en centimes), l'arrondi
		 * de caisse (`round`), de 1 à 100 lignes (`items`, de la forme de `POST marketSale`) et le total que le vendeur a
		 * vu (`total`, en centimes). Ni règlement, ni numéro, ni chaîne, ni sceau : un corps qui en porte est refusé. Le
		 * client n'a aucune tolérance, au contraire d'une vente encaissée : absent, désactivé, absorbé, professionnel,
		 * collectif ou d'une autre structure, il est refusé. Le total que le serveur calcule doit rendre celui que le
		 * vendeur a vu, sinon la vente est refusée.
		 *
		 * Un refus n'écrit rien, ni sur le marché ni ailleurs : la vente reste sur l'appareil, que le vendeur encaisse
		 * autrement ou renvoie. La réponse 201 porte l'identifiant de la vente, qui ne relève plus de cette ressource et
		 * se relit par `sale/{id}`.
		 *
		 * La clé d'envoi (`notPaidKey`, facultative) rend le renvoi sûr : 32 caractères hexadécimaux en minuscules,
		 * tirés par un générateur cryptographique pour cet envoi seul. Le même envoi renvoyé sous la même clé, par la
		 * même personne, rend 200 et la réponse du premier, sans seconde vente, même si le service a été rendu, le
		 * marché clôturé ou le client désactivé depuis. La même clé sous un autre contenu, sur un autre marché, par une
		 * autre personne ou dans une autre structure rend 409 `key_conflict` et n'écrit rien. La réponse
		 * redit la clé reçue, ce qui dit à l'appareil que le serveur l'a lue. Sans clé, le même envoi renvoyé crée une
		 * seconde vente.
		 */
		$this->requestPost('marketSale/notPaid', [], function(\ApiData $data) {

			$eMarket = $this->getMarketPosted($data);

			$fw = new \FailWatch();

			// Le service se cherche au nom de la personne du jeton, qui signe aussi la vente, et non du compte technique
			// sous lequel une clé s'exécute
			MarketDevice_0_1betaApi::writeOrRetry(function() use($data, $eMarket) {
				$data->e = MarketLib::createNotPaidFromMarketDevice($eMarket, $data->body, $data->eAccessToken['user']);
			});

			$fw->validate(onKo: function(\FailWatch $fw) {

				if($fw->has('Sale::canNotSell')) {
					throw new \ApiException('Market is not selling', 'market_not_selling', 412);
				}

				if($fw->has('Sale::market.write')) {
					throw new \ApiException('A school can not sell', 'market_school', 412);
				}

				if($fw->has('MarketDevice::service.required')) {
					throw new \ApiException('No service taken by this device on this market', 'market_device_no_service', 412);
				}

				// Pas un 400 : l'envoi est juste, c'est l'écriture qui a échoué, et il se renvoie tel quel
				if($fw->has('Sale::market.createOnline')) {
					throw new \ApiException('Sale not created, send it again', 'market_sale_not_created', 409);
				}

				if($fw->has('MarketDeviceNotPaid::keyConflict')) {
					throw new \ApiException('This key was already used by another sending', 'key_conflict', 409, []);
				}

				throw new \ResourceApiException($fw);

			});

			if($data->e['replayed']) {
				$data->httpCode = 200;
			} else {
				$data->httpCode = 201;
			}
			$data->push('id', $data->e['id']);

			if($data->e['notPaidKey'] !== NULL) {
				$data->push('notPaidKey', $data->e['notPaidKey']);
			}

		});

		/**
		 * Poser un mode de règlement sur le panier. Avec un montant, il ne prend que celui-ci, ce qui
		 * permet de répartir un paiement mixte — 30 € en espèces, le reste en carte ; c'est l'édition
		 * rapide du montant côté web (payment/payment.p.php, quick(['amountIncludingVat'])). Sans
		 * montant, il solde ce qui reste dû (PaymentMarketLib::fillMethod()), le cas courant.
		 *
		 * Un mode déjà posé voit son montant remplacé plutôt que doublé, sur la ligne du mode encore modifiable
		 * (PaymentMarketLib::getByMethod()) : seul SumUp tient deux lignes, celle payée au TPE, qui ne
		 * change plus, et celle du reste.
		 */
		$this->requestPatch('marketSale/{id}/payment', ['method' => \payment\Method::getValidator('id')], function(\ApiData $data) {

			$eMethod = $this->getMethod($data, $data->get('method'));

			// La cagnotte se règle avec la vente entière qu'un appareil envoie (`POST marketSale`), jamais sur une vente en cours
			if($eMethod['fqn'] === \payment\MethodLib::WALLET) {
				throw new \ApiException('Unknown payment method', 'unknown_method', 404);
			}

			$fw = new \FailWatch();

			if(array_key_exists('amount', $data->body) === FALSE) {

				// Les gardes de la route se sont jugées avant la transaction : la vente se rejuge sous son verrou
				\payment\PaymentMarketLib::fillMethod($data->e, $eMethod, checkMarketStatus: TRUE);

			} else {

				$ePayment = \payment\PaymentMarketLib::getByMethod(\payment\PaymentTransactionLib::getAll($data->e), $eMethod);

				if($ePayment->empty()) {
					$ePayment = new \payment\Payment([
						'method' => $eMethod,
						'status' => \payment\Payment::NOT_PAID
					]);
				}

				// Un règlement encaissé ne se retouche plus, comme sur le web où `quick()` exige `Payment::acceptUpdate()`
				if(
					$ePayment->exists() and
					$ePayment->acceptUpdate() === FALSE
				) {
					\payment\Payment::fail('notUpdatable');
					throw new \ResourceApiException($fw);
				}

				$ePayment->build(['amountIncludingVat'], ['amountIncludingVat' => $data->body['amount']], new \PropertyList($ePayment->exists() ? 'update' : 'create', 'api'));

				if($fw->ko()) {
					throw new \ResourceApiException($fw);
				}

				if($ePayment->exists()) {

					// La vente complète est reportée sur le règlement : PaymentLib::update() recalcule
					// la transaction, qui lit son profil et son état de clôture (cf deleteAll(), même
					// besoin). Celle de getAll() n'est que partiellement sélectionnée.
					$ePayment['sale'] = $data->e;

					// Une clôture, un « Vente payée » ou un import au cahier validé depuis les gardes ci-dessus se lit
					// sous verrou, comme pour le crayon du web
					\payment\PaymentLib::updateForMarketSale($ePayment, ['amountIncludingVat'], 'updateLockedApi');

				} else {
					\payment\PaymentLib::createForMarketSale($data->e, $ePayment, 'updateLockedApi');
				}

			}

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			$data->pushObject(NULL, $this->getById($data));

		});

		/** Retirer un mode de règlement posé par erreur. */
		$this->requestDelete('marketSale/{id}/payment', ['method' => \payment\Method::getValidator('id')], function(\ApiData $data) {

			$fw = new \FailWatch();

			\payment\PaymentMarketLib::deleteMethod($data->e, \payment\PaymentMarketLib::getByMethod(\payment\PaymentTransactionLib::getAll($data->e), $this->getMethod($data, $data->get('method'))), checkMarketStatus: TRUE);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \ResourceApiException($fw));

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * La remise d'un panier, en pourcentage ou en valeur. Elle ne passe pas par getPropertiesUpdate() :
		 * un panier n'a pas de PUT, et sa garde est propre à la caisse — Sale::acceptMarketDiscount() exige
		 * qu'il ne soit ni réglé ni clos, là où une vente ordinaire s'en remet à isLocked().
		 *
		 * Les deux champs se posent ensemble, comme le formulaire web les envoie ensemble : omettre l'un le
		 * remet à zéro, 'discountPercent.prepare' et 'discountValue.check' traitant NULL comme 0.
		 *
		 * `discountValue` est la remise du vendeur : celle que rend la lecture, moins `discountRound`, la part que
		 * l'arrondi de caisse y a ajoutée. L'arrondi se retire, et se refait seul si la structure arrondit
		 * automatiquement.
		 */
		$this->requestPatch('marketSale/{id}/discount', [], function(\ApiData $data) {

			$this->writeInTransaction(function() use($data): void {

				// La vente s'est lue avant la garde, hors de toute transaction : elle se rejuge sous son verrou, tenu
				// jusqu'à l'écriture, sans quoi une vente réglée ou clôturée entre-temps recevrait encore la remise
				if(
					Sale::model()->reloadForUpdate($data->e, ['profile', 'paymentStatus', 'closed']) === FALSE or
					$data->e->acceptMarketDiscount() === FALSE
				) {
					throw new \ApiException('Can not discount this sale', 'accept_market_discount', 412);
				}

				$fw = new \FailWatch();

				$properties = ['discountValue', 'discountPercent'];

				$data->e->build($properties, $data->body, new \PropertyList('update', 'api'));

				if($fw->ko()) {
					throw new \ResourceApiException($fw);
				}

				// Seul SaleLib::update() sait que ces deux propriétés commandent un recalcul de la vente.
				SaleLib::update($data->e, $properties);

				if($fw->ko()) {
					throw new \ResourceApiException($fw);
				}

			});

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * Arrondir un panier aux 10 centimes inférieurs, l'écart partant en remise (SaleLib::round()). La
		 * structure doit l'avoir activé, comme le bouton du web n'apparaît que dans ce cas : le refus est
		 * explicite plutôt que muet, un arrondi qui ne rend rien ne se distinguerait pas d'un arrondi nul.
		 */
		$this->requestPatch('marketSale/{id}/round', [], function(\ApiData $data) {

			$this->writeInTransaction(function() use($data): void {

				// Comme la remise : la vente se rejuge sous son verrou, tenu jusqu'à l'écriture
				if(
					Sale::model()->reloadForUpdate($data->e, ['profile', 'closed', 'invoice', 'preparationStatus']) === FALSE or
					$data->e->isOpen() === FALSE
				) {
					throw new \ApiException('This sale is not open', 'sale_not_open', 412);
				}

				if($data->e['structure']->conf(Configuration::class)->acceptRound() === FALSE) {
					throw new \ApiException('Rounding is not enabled on this structure', 'market_round_disabled', 412);
				}

				$fw = new \FailWatch();

				SaleLib::round($data->e);

				if($fw->ko()) {
					throw new \ResourceApiException($fw);
				}

			});

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * Encaisser : la vente passe à livrée et entre dans les totaux du marché. MarketLib::doPaidMarketSale()
		 * refuse par Fail::log() suivi d'un return — sans ce FailWatch, un panier sans règlement ou dont
		 * les règlements ne tombent pas juste rendrait 200 sans avoir rien encaissé.
		 */
		$this->requestPatch('marketSale/{id}/pay', [], function(\ApiData $data) {

			if($data->e->acceptMarketSaleUpdate() === FALSE) {
				throw new \ApiException('Can not update this sale', 'accept_market_sale_update', 412);
			}

			$fw = new \FailWatch();

			MarketLib::doPaidMarketSale($data->e);

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * Attribuer un client à un panier. La ressource sale porte déjà cette route, mais son profil la
		 * réserve aux ventes ordinaires : sans celle-ci, un panier resterait anonyme pour toujours, et
		 * marketSale/{id}/dissociate — qui exige un client — serait hors d'atteinte.
		 *
		 * SaleLib::updateCustomer() connaît le cas de la caisse : sur un panier en cours encore sans remise, il
		 * reporte au passage la remise attachée à celui qu'on pose.
		 */
		$this->requestPatch('marketSale/{id}/customer', [], function(\ApiData $data) {

			if($data->e->acceptUpdateCustomer() === FALSE) {
				throw new \ApiException('Can not update the customer of this sale', 'accept_update_customer', 412);
			}

			if(array_key_exists('customer', $data->body) === FALSE) {
				throw new \ApiException('Missing customer', 'missing_customer', 400);
			}

			$fw = new \FailWatch();

			$data->e->build(['customer'], $data->body, new \PropertyList('update', 'api'));

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			SaleLib::updateCustomerLocked($data->e, $data->e['customer'], 'customer.lockedApi');

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \ResourceApiException($fw));

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * Le ticket de caisse, envoyé au client par email. Il n'a de sens qu'une fois la vente encaissée
		 * (Sale::acceptSendTicket()), et l'envoi clôt le ticket au passage : le suivant portera la mention
		 * de duplicata, comme une réimpression côté web.
		 *
		 * L'adresse n'est pas celle du client : une vente de caisse est anonyme, on demande son email à
		 * quelqu'un qui est devant soi.
		 *
		 * `requestedAt` porte l'instant de la demande sur l'appareil, en millisecondes, comme la demande
		 * différée d'un poste de caisse (doTicketEmail) : le client qui n'a pas lu la réponse renvoie la même
		 * demande, qui rend 200 sans second e-mail, et un autre instant envoie un duplicata
		 * (MarketLib::sendTicketOnce()).
		 *
		 * Aucun service n'est exigé : la route suit doSendTicket de la caisse en ligne (page/market.p.php),
		 * où tout vendeur du marché envoie le ticket de n'importe laquelle de ses ventes.
		 *
		 * Les refus de l'envoi sont ceux de la caisse en ligne, posés par MarketLib::sendTicket() avant que la vente
		 * se ferme : une structure qui n'est pas installée (Structure::notInstalled), une vente qui porte un avoir
		 * (Sale::marketCorrected), une installation où l'e-mail est fermé (Mail::closed). Une réponse 200 dit donc
		 * que l'e-mail est parti en file, ou que la même demande l'y avait déjà mis.
		 */
		$this->requestPatch('marketSale/{id}/ticket', [], function(\ApiData $data) {

			if($data->e->acceptSendTicket() === FALSE) {
				throw new \ApiException('Can not send a ticket for this sale', 'accept_send_ticket', 412);
			}

			// Un nombre JSON vaut l'instant écrit en chiffres
			$requestedAt = $data->body['requestedAt'] ?? NULL;

			if(is_int($requestedAt)) {
				$requestedAt = (string)$requestedAt;
			}

			if(MarketLib::checkTicketRequestedAt($requestedAt) === FALSE) {
				throw new \ApiException('Missing or invalid requestedAt', 'invalid_requested_at', 400);
			}

			$fw = new \FailWatch();

			$email = $data->body['email'] ?? NULL;

			if(\Filter::check('email', $email) === FALSE) {
				Sale::fail('ticket.email');
			}

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			// Sous une clé, le compte connecté est celui de l'API : la personne du jeton signe la fermeture et l'envoi
			MarketLib::sendTicketOnce($data->e, $email, MarketLib::TICKET_API, $requestedAt, $data->eAccessToken['user']);

			// La vente a pu être annulée depuis que la garde l'a lue
			if($fw->has('Sale::marketTicket')) {
				throw new \ApiException('Can not send a ticket for this sale', 'accept_send_ticket', 412);
			}

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			$data->pushObject(NULL, $this->getById($data));

		});

		/**
		 * Le ticket qu'un appareil va imprimer pour une vente qu'il n'a pas encaissée, d'un autre poste ou saisie à l'écran :
		 * la vente se ferme sans e-mail, comme « Imprimer » de la caisse en ligne (`doCloseTicket`, page/market.p.php), et la
		 * réponse dit s'il imprime l'original ou un duplicata. Une vente encaissée par l'appareil passe par l'acte scellé
		 * de son service (`PATCH marketDevice/{id}/ticket`).
		 *
		 * `ticketKey`, 32 caractères hexadécimaux minuscules tirés par l'appareil pour cette impression, rend le renvoi
		 * sûr (MarketLib::closeTicketOnce()) : la même demande de la même personne retrouve sa réponse. Aucun service n'est
		 * exigé, comme pour le ticket par e-mail.
		 */
		$this->requestPatch('marketSale/{id}/closeTicket', [], function(\ApiData $data) {

			$ticketKey = $data->body['ticketKey'] ?? NULL;

			$fw = new \FailWatch();

			if(MarketLib::checkTicketKey($ticketKey) === FALSE) {
				Sale::fail('ticketKey.check');
				throw new \ResourceApiException($fw);
			}

			$ticket = NULL;

			MarketDevice_0_1betaApi::writeOrRetry(function() use($data, $ticketKey, &$ticket) {
				$ticket = MarketLib::closeTicketOnce($data->e, $ticketKey, $data->eAccessToken['user']);
			});

			$fw->validate(onKo: function(\FailWatch $fw) {

				if($fw->has('Sale::marketTicket')) {
					throw new \ApiException('This sale has no ticket', 'accept_ticket', 412);
				}

				if($fw->has('Sale::marketCorrected')) {
					throw new \ApiException('This sale has a credit note', 'ticket_corrected', 412);
				}

				throw new \ResourceApiException($fw);

			});

			$data->pushObject(NULL, $this->getById($data));
			$data->push('ticket', $ticket);
			$data->push('document', $data->e['document']);

		});

		/**
		 * Sortir une vente de la caisse : elle devient une vente ordinaire, livrée, et ses lignes perdent
		 * le rattachement à l'article du marché (MarketLib::dissociateMarketSale()). C'est ce qu'on fait
		 * d'un client qui repart sans payer et qu'on refacturera — d'où l'exigence d'un client, une vente
		 * anonyme sortie de la caisse n'étant réclamable à personne.
		 *
		 * L'appel ne rend pas la vente : elle ne relève plus de cette ressource. Son id ne change pas,
		 * elle se relit par sale/{id}.
		 */
		$this->requestPatch('marketSale/{id}/dissociate', [], function(\ApiData $data) {

			if($data->e->acceptMarketSaleUpdate() === FALSE) {
				throw new \ApiException('Can not update this sale', 'accept_market_sale_update', 412);
			}

			if($data->e['customer']->empty()) {
				throw new \ApiException('This sale has no customer', 'missing_customer', 412);
			}

			$fw = new \FailWatch();

			// Refus par Fail::log() suivi d'un return quand les règlements posés ne tombent pas juste :
			// sans ce watcher, l'appel rendrait 200 sans avoir rien sorti de la caisse.
			MarketLib::dissociateMarketSale($data->e);

			if($fw->ko()) {
				throw new \ResourceApiException($fw);
			}

			$data->push('id', $data->e['id']);

		});

		/**
		 * Une vente de caisse est anonyme le plus souvent, et jamais livrée : ce qui compte est son marché,
		 * son encaissement, et ses lignes quand on la lit seule. La remise en sort parce qu'elle s'y pose,
		 * et parce que l'arrondi la déplace sans que le client ait demandé un montant.
		 */
		$this->element(
			'selling\Sale',
			fn(\ApiData $data) => [
				'id', 'market', 'customer', 'deliveredAt', 'createdAt',
				'type', 'taxes', 'hasVat', 'vatApplication',
				'priceExcludingVat', 'priceIncludingVat', 'vat',
				'discountPercent', 'discountValue', 'discountRound',
				'itemsCount', 'organic', 'conversion', 'nature',
				'preparationStatus', 'paymentStatus', 'paymentAmount', 'paidAt', 'closed', 'secured', 'marketDevice',
				...($this->isList($data) ? ['correctedSale', 'correctedBy'] : ['items', 'payments', 'readerCheckoutSent']),
				// Une correction se prépare devant le client : ce que la vente a scellé se lit au moment du geste, sur elle
				// seule, et ne sort ni d'une liste ni de la réponse d'une écriture
				...($this->isRead($data) ? ['correction', 'correctedSale', 'correctedBy', 'credited'] : []),
				// Ce que le ticket imprime de plus, lu avant de l'imprimer
				...($this->isRead($data) ? ['document', 'soldAt', 'marketSequence', 'vatByRate'] : [])
			],
			[
				'itemsCount' => fn(\ApiData $data, Sale $e) => $e['items'],
				'items' => fn(\ApiData $data, Sale $e) => $data->exportCollection($e['cItem']),
				// marketParent sort sous le nom de la ressource qui le désigne
				'market' => fn(\ApiData $data, Sale $e) => $e['marketParent']->empty() ? NULL : $e['marketParent']['id'],
				'payments' => fn(\ApiData $data, Sale $e) => Sale_0_1betaApi::getPayments($e['cPayment'], market: TRUE),
				'readerCheckoutSent' => fn(\ApiData $data, Sale $e) => $e['readerCheckoutSent'],
				'correction' => fn(\ApiData $data, Sale $e) => MarketLib::getMarketCorrect($e),
				'correctedSale' => fn(\ApiData $data, Sale $e) => $e->isMarketDeviceCorrection() ? $e['duplicateOf']['id'] : NULL,
				'correctedBy' => fn(\ApiData $data, Sale $e) => $e['correctedBy'],
				// NULL quand la caisse du site ne donne pas de ticket : une vente en cours ou annulée, l'avoir d'un poste
				'soldAt' => fn(\ApiData $data, Sale $e) => $e->acceptSendTicket() ? $e->getTicketAt() : NULL,
				'marketSequence' => fn(\ApiData $data, Sale $e) => $e->getTicketSequence(MarketDeviceSetAsideLib::getBySale($e)),
				'vatByRate' => fn(\ApiData $data, Sale $e) => $e['hasVat'] ? $e['vatByRate'] : [],
			],
			fn(Sale $e) => $e['profile'] === Sale::SALE_MARKET
		);

	}

	/**
	 * Une route `requestPatch()` s'exécute hors de toute transaction, à la différence d'`update()` et de `delete()`, et
	 * un verrou y lève : la transaction s'ouvre ici, tenue de la garde à l'écriture, et un refus la défait.
	 */
	private function writeInTransaction(\Closure $write): void {

		$transaction = \ApiRoute::beginTransactionOf(Sale::model());
		$success = FALSE;

		try {
			$write();
			$success = TRUE;
		} finally {
			\ApiRoute::endTransactionOf($transaction, $success);
		}

	}

	/**
	 * Le mode de règlement demandé, parmi ceux que la caisse propose pour ce client
	 * (MethodLib::getForMarket()) : un mode réservé à la boutique en ligne n'y est pas.
	 *
	 * La garde de la vente est ici plutôt que dans chaque route : les trois gestes sur les règlements
	 * partagent celle du web, Sale::acceptMarketSaleUpdate().
	 */
	private function getMethod(\ApiData $data, int $method): \payment\Method {

		if($data->e->acceptMarketSaleUpdate() === FALSE) {
			throw new \ApiException('Can not update this sale', 'accept_market_sale_update', 412);
		}

		$cMethod = \payment\MethodLib::getForMarket($data->e['structure'], $data->e['customer']);

		if($cMethod->offsetExists($method) === FALSE) {
			throw new \ApiException('Unknown payment method', 'unknown_method', 404);
		}

		return $cMethod[$method];

	}

	/**
	 * Le test est ici et non dans la closure de element() : ApiDocLib::getObjectFields() lit le source
	 * de celle-ci et prend toute chaîne entre apostrophes pour un nom de champ, si bien que 'List' et
	 * 'requestRoute' finissaient publiés comme propriétés du schéma.
	 */
	private function isList(\ApiData $data): bool {

		return str_ends_with($data->routeInfo['requestRoute'], 'List');

	}

	/** La vente lue pour elle-même, par `GET marketSale/{id}` : le test est ici pour la raison que dit isList(). */
	private function isRead(\ApiData $data): bool {

		return (
			$data->routeInfo['requestMethod'] === 'GET' and
			$this->isList($data) === FALSE
		);

	}

	public function getSelection(\ModuleModel $m): array {

		return parent::getSelection($m) + self::getSaleDelegates() + ['correctedBy' => MarketLib::delegateCorrectedBy()];

	}

	/**
	 * Ce que la sortie d'une vente de caisse lit en plus de la vente, ses lignes, ses règlements et l'envoi au TPE qui
	 * l'attend : la vente dont un service remplace un règlement sort sous la même forme
	 * (`marketDevice/{id}/replacePayment`).
	 */
	public static function getSaleDelegates(): array {

		return [
			'cItem' => ItemLib::delegateBySale(),
			'cPayment' => \payment\PaymentTransactionLib::delegateBySale(),
			'readerCheckoutSent' => fn(Sale $e) => \payment\TerminalLib::isSentBySale($e)
		];

	}

	/** Le marché que nomme le corps d'un envoi de l'appareil (`market`), parmi ceux de la structure. */
	private function getMarketPosted(\ApiData $data): Sale {

		if(array_key_exists('market', $data->body) === FALSE) {
			throw new \ApiException('Missing market', 'missing_market', 400);
		}

		// MySQL compare une chaîne à un entier par son début numérique : « 12abc » désignerait le marché 12
		if(Sale::model()->check('id', $data->body['market']) === FALSE) {
			throw new \ApiException('Unknown market', 'unknown_market', 404);
		}

		$eMarket = new SaleModel()
			->select(Sale::getSelection())
			->whereStructure($data->eStructure)
			->whereProfile(Sale::MARKET)
			->whereId($data->body['market'])
			->get();

		if($eMarket->empty()) {
			throw new \ApiException('Unknown market', 'unknown_market', 404);
		}

		return $eMarket;

	}

	public function getNewModel(\ApiData $data): SaleModel {

		return new SaleModel()
			->whereStructure($data->eStructure)
			->whereProfile(Sale::SALE_MARKET);

	}

	public function getNewElement(\ApiData $data): Sale {

		return new Sale([
			'structure' => $data->eStructure,
			'profile' => Sale::SALE_MARKET,
			'source' => 'sale-direct',
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date()
		]);

	}

}
?>
