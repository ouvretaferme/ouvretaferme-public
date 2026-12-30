/**
 * Les ventes en cours que le poste de caisse partage avec les autres écrans du marché (chantier caisse, lot R17), et
 * celles qu'il transfère à un autre poste de caisse ou en reçoit (lot R18).
 *
 * Le poste envoie la liste entière de ses ventes en cours quelques secondes après un geste, puis à intervalle tant
 * qu'il est ouvert : le serveur y lit aussi qu'il est en vie. La réponse dit ce que le serveur a pris, les ventes
 * déjà transférées que le poste garde encore, celles qu'un autre poste lui a transférées, les postes de caisse
 * auxquels transférer, et ce que les autres postes partagent, que la liste compare à ses lignes pour se relire quand
 * elles diffèrent. Un écran de la caisse sans poste ouvert sur l'appareil ne fait que cette comparaison.
 *
 * Un seul onglet partage à la fois (le verrou du partage) : deux onglets qui reçoivent la même vente n'en créent
 * qu'une, et la base de l'appareil le garantit encore (SellingMarketDeviceStore.receiveDraft()).
 *
 * Un écran visible demande au serveur si le marché a changé (`marketDevice:changes`), souvent après un geste ou un
 * changement reçu, puis de plus en plus rarement, et plus du tout au-delà du dernier palier, jusqu'au geste ou au retour
 * suivant (`SellingSetting::MARKET_CHANGES_STEPS`). Quand le marché a changé, le poste ouvert partage aussitôt, et un écran
 * sans poste relit ce que les autres partagent. Un onglet caché ne relit rien et relit tout dès qu'il revient, et la
 * relecture d'un onglet vaut pour les autres onglets du même poste, qui repoussent la leur. Le partage d'un poste ouvert
 * continue onglet caché, il porte son signe de vie.
 */
class SellingMarketDeviceShare {

	// Le partage suit le dernier geste de ce délai, que les gestes rapprochés repoussent
	static SHARE_DELAY = 3000;

	// Le partage suivant d'un poste ouvert, sans geste
	static WATCH_DELAY = 15000;

	// Ce que l'onglet qui reçoit la relecture des changements d'un autre attend de plus que lui : l'onglet qui a relu
	// repart avant, et sa diffusion repousse les autres à chaque tour, donc un seul onglet relit tant qu'il vit
	static WATCH_MARGIN = 5000;

	// La relecture des changements du marché : son minuteur, l'heure à laquelle il part, et la requête en cours, pendant
	// laquelle aucun autre minuteur ne se pose. `changesMarket` est le marché qu'elle suit, null quand elle s'est arrêtée
	// hors de la caisse
	static changesTimer = null;
	static changesAt = 0;
	static changesReading = false;
	static changesMarket = null;

	// Le dernier changement vu, que chaque réponse compare par différence : il peut reculer (`\api\LiveLib::getLast()`).
	// Null, la relecture suivante relit tout
	static last = null;

	// L'heure du dernier geste ou du dernier changement reçu, d'où se lit le palier
	static activeAt = 0;

	// Les relectures arrêtées au-delà du dernier palier, jusqu'au geste ou au retour suivant
	static stopped = false;

	// Les échecs de suite, dont chacun double l'intervalle jusqu'au plafond
	static errors = 0;

	// Le refus déjà dit à l'écran, jusqu'à la relecture suivante qui aboutit
	static refused = false;

	// Ce que le serveur rend à chaque relecture, en secondes : l'intervalle plancher, les paliers et le silence d'un poste.
	// Les paliers et le plancher valent dès le chargement ceux du serveur (`SellingSetting::MARKET_CHANGES_STEPS`), que
	// la première réponse remplace : un écran dont aucune relecture n'aboutit s'espace et s'arrête comme les autres
	static delay = 3;
	static steps = [[60, 3], [300, 10], [1800, 30], [7200, 60]];
	static silence = null;

	// La dernière relecture des autres postes sur un écran sans poste ouvert, d'où se lit le silence d'un poste
	static watchedAt = 0;

	static listening = false;

	static timer = null;

	// Le minuteur posé est celui de la relecture des autres postes, et non celui du partage d'un poste ouvert
	static watching = false;

	// La relecture arrêtée par un onglet caché, que le rendu du retour sur l'onglet relance sans attendre
	static paused = false;

	// Le canal par lequel un onglet donne sa relecture aux autres onglets du même poste
	static channel = null;

	// Les postes de caisse auxquels transférer, que le menu de la vente montre (MarketDeviceDraftUi::getTargets()), et
	// leur nombre, qui grise le transfert quand le poste est seul sur le marché
	static targets = 0;
	static targetsHtml = '';

	// Le nombre de postes que l'onglet Postes montre vient du serveur avec la page : seul un partage qui suit un autre
	// partage sait qu'il a changé depuis
	static targetsShared = false;

	// Les ventes dont le transfert attend sa réponse : elles se figent sans dire qu'elles attendent le réseau
	static inflight = new Set();

	// Les ventes reçues d'un autre poste de caisse dont la ligne n'est pas encore dessinée : chaque rendu redessine la
	// liste entière, donc le voile se pose au dessin qui la montre (SellingMarketDeviceSale.drawList())
	static flashing = new Set();

	/** Le nombre de ventes en cours que le serveur prend d'un poste (`data-share-drafts`), null hors de la caisse. */
	static getLimit() {

		const limit = SellingMarketDevice.getMark()?.dataset.shareDrafts;

		return (limit === undefined) ? null : parseInt(limit);

	}

	/** Vrai quand l'appareil tient un poste ouvert, qui partage ; sinon l'écran ne fait que relire les autres postes. */
	static isOpen(entry) {
		return (entry !== null && entry.state === 'open' && entry.disconnected !== true);
	}

	/**
	 * Le partage suivant posé sur un poste ouvert, bientôt après un geste, et la relecture des changements du marché.
	 * Appelé à chaque rendu de la caisse, il ne lève jamais. Le retour sur l'onglet redessine la caisse
	 * (SellingMarketDevice.resume()), donc passe ici, et relit tout de suite ce qu'un onglet caché n'a pas relu.
	 */
	static schedule(context, entry) {

		clearTimeout(this.timer);
		this.timer = null;

		if(this.getLimit() === null) {
			this.stopChanges();
			return;
		}

		const open = this.isOpen(entry);

		this.watching = (open === false);

		// L'onglet écoute les relectures des autres avant sa première, qu'il n'a alors plus à faire
		this.getChannel();
		this.listen();

		if(open) {
			this.timer = setTimeout(() => this.run(context), this.getDelay(open));
		}

		if(document.visibilityState === 'hidden') {
			this.paused = true;
			this.stopChanges();
			return;
		}

		// Au retour sur l'onglet ou à l'arrivée sur la caisse, tout se relit, puis au plus court
		if(this.paused || this.changesMarket !== context.market) {

			this.paused = false;
			this.changesMarket = context.market;
			this.restartChanges(context);

		}

	}

	/** Les gestes dans la caisse, qui ramènent les relectures au plus court. */
	static listen() {

		if(this.listening) {
			return;
		}

		this.listening = true;

		const touch = () => {

			const context = SellingMarketDevice.getContext();

			if(context !== null && this.getLimit() !== null) {
				this.touch(context);
			}

		};

		document.addEventListener('pointerdown', touch, true);
		document.addEventListener('keydown', touch, true);
		window.addEventListener('focus', touch);

		// L'onglet caché arrête les relectures, même quand aucun minuteur ne part pendant qu'il l'est : son retour
		// redessine la caisse, qui reprend tout au plus court (schedule())
		document.addEventListener('visibilitychange', () => {

			if(document.visibilityState === 'hidden') {
				this.paused = true;
				this.stopChanges();
			}

		});

	}

	/**
	 * Un geste : la relecture suivante revient au plus court, sans repousser celle qui part plus tôt, et après l'arrêt,
	 * tout se relit.
	 */
	static touch(context) {

		if(this.paused || this.changesMarket !== context.market) {
			return;
		}

		if(this.stopped) {
			this.restartChanges(context);
			return;
		}

		this.activeAt = Date.now();

		if(this.changesReading) {
			return;
		}

		const delay = this.getChangesDelay();

		if(delay !== null && (this.changesTimer === null || this.changesAt > Date.now() + delay)) {
			this.planChanges(context, delay);
		}

	}

	/** Les relectures reprises de zéro : la première relit tout, les suivantes au plus court. */
	static restartChanges(context) {

		this.last = null;
		this.errors = 0;
		this.stopped = false;
		this.activeAt = Date.now();

		if(this.changesReading === false) {
			this.planChanges(context, 0);
		}

	}

	static stopChanges() {

		clearTimeout(this.changesTimer);
		this.changesTimer = null;

	}

	static planChanges(context, delay) {

		clearTimeout(this.changesTimer);

		this.changesAt = Date.now() + delay;
		this.changesTimer = setTimeout(() => this.readChanges(context), delay);

	}

	/** L'intervalle de la relecture suivante, en millisecondes, null au-delà du dernier palier. */
	static getChangesDelay() {

		const idle = (Date.now() - this.activeAt) / 1000;
		const step = this.steps.find(([until]) => idle < until);

		if(step === undefined) {
			return null;
		}

		const ceiling = this.steps[this.steps.length - 1][1];

		return Math.max(Math.min(step[1] * 2 ** this.errors, ceiling), this.delay) * 1000;

	}

	/**
	 * Le dernier changement du marché, comparé à celui que l'écran a vu : quand il diffère, le poste ouvert partage et un
	 * écran sans poste relit les autres. Un écran sans poste relit aussi les autres quand un poste dont la liste montre une
	 * vente a pu se taire depuis la relecture précédente : son silence se lit à l'heure, aucun changement ne le dit.
	 */
	static readChanges(context) {

		this.changesTimer = null;

		if(this.getLimit() === null || SellingMarketDevice.getContext()?.market !== context.market) {
			this.changesMarket = null;
			return Promise.resolve();
		}

		if(document.visibilityState === 'hidden') {
			this.paused = true;
			return Promise.resolve();
		}

		this.changesReading = true;

		const network = SellingMarketDeviceSend.network;
		const query = SellingMarketDeviceSend.query();

		return query
			.method('get')
			.url('/selling/marketDevice:changes?market='+ context.market)
			.fetch()
			.then(json => {

				SellingMarketDeviceSend.setNetwork(true);

				// Une session perdue ou un rôle retiré : la relecture des autres postes, ou le partage, le dit à l'écran, une
				// fois, et les relectures suivantes s'espacent jusqu'à l'arrêt sans le redire
				if(typeof json.last !== 'number') {

					this.errors++;

					if(this.refused === false) {
						this.refused = true;
						return this.rerun(context);
					}

					return;

				}

				this.errors = 0;
				this.refused = false;
				this.delay = json.delay;
				this.steps = json.steps;
				this.silence = json.silence;

				const changed = (json.last !== this.last);

				this.last = json.last;

				this.getChannel().postMessage({
					structure: context.structure,
					market: context.market,
					user: context.user,
					last: json.last
				});

				if(changed) {
					this.activeAt = Date.now();
					return this.rerun(context);
				}

				if(
					this.watching &&
					Date.now() - this.watchedAt >= this.silence * 1000 &&
					this.isShowingOthers()
				) {
					return this.rerun(context);
				}

			}, () => {

				this.errors++;

				SellingMarketDeviceSend.setNetwork(SellingMarketDeviceSend.isUnanswered(query) === false);

				if(SellingMarketDeviceSend.network !== network) {
					return SellingMarketDevice.render(context);
				}

			})
			.catch(() => null)
			.then(() => {

				this.changesReading = false;

				if(
					this.changesTimer !== null ||
					this.paused ||
					this.changesMarket !== context.market
				) {
					return;
				}

				const delay = this.getChangesDelay();

				this.stopped = (delay === null);

				if(delay !== null) {
					this.planChanges(context, delay);
				}

			});

	}

	/** Le partage du poste ouvert, ou la relecture des autres postes, tout de suite et à la place de celui qui attendait. */
	static rerun(context) {

		clearTimeout(this.timer);
		this.timer = null;

		return this.run(context);

	}

	/** Vrai quand la liste montre une vente en cours d'un autre poste. */
	static isShowingOthers() {

		const own = SellingMarketDevice.id;

		return Array.from(document.querySelectorAll('[data-market-device-shared]'))
			.some(node => parseInt(node.dataset.marketDeviceShared) !== own);

	}

	/**
	 * Le délai du partage suivant, bref après un geste sur un poste ouvert (`gesture`). Hors ligne, il est bref aussi : le
	 * partage est le premier échange qui voit le réseau revenu, et la marque, la vente payée qu'on ouvre ou la clôture
	 * perdue l'attendent.
	 */
	static getDelay(gesture) {
		return (gesture || SellingMarketDeviceSend.network === 'offline') ? this.SHARE_DELAY : this.WATCH_DELAY;
	}

	/** Le partage du poste ouvert, ou la relecture des autres postes sans lui, puis le partage suivant posé. */
	static run(context) {

		this.timer = null;

		let taken = false;

		return navigator.locks.request(SellingMarketDeviceSend.getLockName('selling-market-device-share-', context), {ifAvailable: true}, lock => {

			// Un autre onglet partage déjà le poste : il en lit la réponse pour tous
			if(lock === null) {
				taken = true;
				return null;
			}

			return SellingMarketDeviceStore.read(context).then(entry => {

				if(this.isOpen(entry)) {
					return this.retry(context, entry).then(() => this.share(context, entry));
				}

				// L'onglet caché depuis que le minuteur est parti
				if(document.visibilityState === 'hidden') {
					this.paused = true;
					return null;
				}

				return this.watch(context);

			});

		})
			.catch(() => null)
			.then(() => {

				// Un rendu fait pendant le partage a déjà posé le suivant
				if(this.timer !== null) {
					return;
				}

				// Le partage de l'autre onglet a pu partir avant le changement qui a fait relancer celui-ci, que personne ne
				// relancerait : il repart bientôt, comme après un geste
				if(taken) {
					this.timer = setTimeout(() => this.run(context), this.getDelay(true));
					return;
				}

				// Un écran sans poste ne relit les autres qu'au changement suivant (readChanges())
				if(this.watching === false) {
					this.timer = setTimeout(() => this.run(context), this.getDelay(false));
				}

			});

	}

	/**
	 * La vente en cours dans la forme que le serveur en prend (MarketDeviceDraftLib::share()), en entiers. Seule une vente
	 * reçue par transfert porte `transfer`, que le transfert lui-même ne prend pas (MarketDeviceDraftLib::transfer()).
	 */
	static getBody(stored, transfer = true) {

		const draft = SellingMarketDeviceDraft.copy(stored);

		const body = {
			id: draft.id,
			revision: draft.revision,
			createdAt: draft.createdAt,
			customer: draft.customer,
			total: draft.total,
			discountPercent: draft.discountPercent,
			discountValue: draft.discountValue,
			round: draft.round,
			items: draft.items,
			payments: draft.payments.map(payment => (payment.checkout === undefined) ?
				{method: payment.method, amount: payment.amount} :
				{method: payment.method, amount: payment.amount, checkout: payment.checkout})
		};

		if(transfer && draft.transfer !== null) {
			body.transfer = draft.transfer;
		}

		return body;

	}

	static share(context, entry) {

		const network = SellingMarketDeviceSend.network;
		const denied = SellingMarketDeviceSend.denied;
		const query = SellingMarketDeviceSend.query();

		return SellingMarketDeviceStore.getDrafts(context)
			.then(drafts => query
				.url('/selling/marketDevice:doShareDrafts')
				.body({
					market: context.market,
					key: entry.key,
					// Les plus récentes, sous le plafond du serveur : une vente au-delà se partage dès qu'une autre part.
					// Une vente sans ligne n'a rien à montrer ailleurs
					drafts: JSON.stringify(drafts
						.filter(draft => draft.items.length > 0)
						.sort((draft1, draft2) => draft2.createdAt.localeCompare(draft1.createdAt))
						.slice(0, this.getLimit())
						.map(draft => this.getBody(draft)))
				})
				.fetch())
			.then(
				json => {
					SellingMarketDeviceSend.setNetwork(true);
					// Le partage suit chaque geste : c'est lui qui dit le premier un rôle de vente retiré, avant « Encaisser »
					SellingMarketDeviceSend.denied = (json.denied === true);
					return this.receive(context, json);
				},
				() => {
					SellingMarketDeviceSend.setNetwork(SellingMarketDeviceSend.isUnanswered(query) === false);
					return false;
				}
			)
			.then(changed => (changed || SellingMarketDeviceSend.network !== network || SellingMarketDeviceSend.denied !== denied) ? SellingMarketDevice.render(context) : null);

	}

	/**
	 * La réponse du partage appliquée à l'appareil. Rend vrai quand la caisse doit se redessiner : une vente partie ou
	 * arrivée, ou des postes de caisse auxquels transférer qui ont changé.
	 */
	static receive(context, json) {

		// Une session perdue répond par l'écran du service, qui le dit déjà, et un rôle retiré par `denied` seul
		if(json.shared === undefined) {
			return Promise.resolve(false);
		}

		const changed = (json.targetsHtml !== this.targetsHtml);

		// Un autre poste de caisse ouvert ou rendu change le nombre de postes de l'onglet Postes : il se relit quand le
		// nombre des autres postes change, et un partage qui ne change rien ne coûte aucune requête
		if(this.targetsShared && json.targets !== this.targets) {
			SellingMarketDevice.refreshCancel(context);
		}

		this.targets = json.targets;
		this.targetsShared = true;
		this.targetsHtml = json.targetsHtml;

		// Les ventes parties chez un autre poste : celles que l'appareil n'a pas données lui-même lui ont été prises
		// pendant son silence (`taken`), et le vendeur l'apprend. Une réponse d'avant le lot cloture-recuperer n'en porte pas
		const taken = new Set(json.taken ?? []);
		let lost = false;

		const transferred = json.transferred.map(id => SellingMarketDeviceStore.readDraft(context, id)
			.then(draft => (draft === null) ? false : SellingMarketDeviceStore.deleteDraft(context, id, draft.revision).then(deleted => {

				if(deleted && taken.has(id) && SellingMarketDeviceDraft.isTransferring(draft) === false) {
					lost = true;
				}

				return deleted;

			})));

		const received = json.received.map(draft => this.add(context, draft));

		return Promise.all([...transferred, ...received]).then(results => {

			if(lost) {
				Lime.Alert.showStaticError(json.takenMessage);
			}

			this.compare(context, json.others, json.sales);

			return changed || results.includes(true);

		});

	}

	/**
	 * La vente qu'un autre poste de caisse a transférée, créée sur l'appareil sous un id à lui, avec la grille de son
	 * client. Elle se dit par une pastille, et sa ligne s'éclaire dans la liste.
	 */
	static add(context, received) {

		return this.store(context, received).then(id => {

			if(id === null) {
				return false;
			}

			Lime.Alert.showToast({
				message: received.message,
				icon: SellingMarketDeviceSale.getToastIcon()
			});

			this.flashing.add(id);

			return true;

		});

	}

	/**
	 * La vente reçue écrite dans la base de l'appareil, sous un id à lui que la promesse rend, ou null quand une vente
	 * du poste prend déjà la même ligne du serveur.
	 */
	static store(context, received) {

		const {grid, message, ...body} = received;

		const draft = {
			...body,
			structure: context.structure,
			market: context.market,
			user: context.user,
			grid: Object.fromEntries(grid.map(({parent, ...article}) => [parent, article])),
			charge: null,
			transferring: null
		};

		const attempt = (id, remaining) => SellingMarketDeviceStore.receiveDraft(context, {...draft, id: id})
			.then(added => added ? id : null, error => (remaining > 0) ? attempt(id + 1, remaining - 1) : Promise.reject(error));

		return attempt(Date.now(), 3);

	}

	/**
	 * Les ventes des autres postes que la liste montre, comparées à celles qu'ils partagent (`others`,
	 * MarketDeviceDraftLib::getSignature()) : la liste se relit quand elles diffèrent. Celles du poste de l'appareil
	 * n'en sont pas, il les dessine lui-même. Les ventes du marché se comparent de même à celles que la liste a lues
	 * (`sales`, MarketLib::getSalesSignature()) : une vente qu'un autre poste envoie, ou son avoir, ne change rien aux
	 * ventes en cours partagées, et ne se verrait qu'au rechargement.
	 */
	static compare(context, others, sales) {

		const own = SellingMarketDevice.id;

		const expected = others
			.filter(([, device]) => device !== own)
			.map(signature => signature.join('-'))
			.sort();

		const shown = Array.from(document.querySelectorAll('[data-market-device-shared]'))
			.filter(node => parseInt(node.dataset.marketDeviceShared) !== own)
			.map(node => [node.dataset.id, node.dataset.marketDeviceShared, node.dataset.revision, node.dataset.stale === '1'].join('-'))
			.sort();

		// Une liste rendue sans poste n'en porte pas, et un onglet chargé avant le lot G2l diffuse sa relecture sans elles
		const salesShown = document.querySelector('[data-market-device-sales]')?.dataset.marketDeviceSales ?? null;

		if(
			expected.join(' ') !== shown.join(' ') ||
			(salesShown !== null && typeof sales === 'string' && sales !== salesShown)
		) {
			SellingMarketDeviceSale.refreshList(context).catch(() => null);
		}

	}

	/**
	 * Les ventes des autres postes relues, sur un écran de la caisse dont l'appareil n'a pas de poste ouvert, et données
	 * aux autres onglets du même poste (onWatched()). C'est le seul échange d'un tel écran : il dit aussi le réseau revenu,
	 * le rôle de vente retiré et la caisse clôturée, depuis un autre appareil ou par une clôture dont la réponse s'est perdue.
	 */
	static watch(context) {

		const network = SellingMarketDeviceSend.network;
		const denied = SellingMarketDeviceSend.denied;
		const query = SellingMarketDeviceSend.query();

		return query
			.method('get')
			.url('/selling/marketDevice:shared?market='+ context.market)
			.fetch()
			.then(json => {

				SellingMarketDeviceSend.setNetwork(true);
				SellingMarketDeviceSend.denied = (json.denied === true);

				// Un rôle retiré ne dit rien des autres postes, ni de la caisse
				if(SellingMarketDeviceSend.denied) {
					return;
				}

				this.watchedAt = Date.now();

				SellingMarketDeviceSend.setSelling(context.market, json.selling);

				this.compare(context, json.others, json.sales);

				this.getChannel().postMessage({
					structure: context.structure,
					market: context.market,
					user: context.user,
					others: json.others,
					sales: json.sales
				});

			}, () => SellingMarketDeviceSend.setNetwork(SellingMarketDeviceSend.isUnanswered(query) === false))
			.then(() => {

				if(SellingMarketDevice.leaveSelling(context) === false && (SellingMarketDeviceSend.network !== network || SellingMarketDeviceSend.denied !== denied)) {
					return SellingMarketDevice.render(context);
				}

			});

	}

	static getChannel() {

		if(this.channel === null) {
			this.channel = new BroadcastChannel('selling-market-device-shared');
			this.channel.addEventListener('message', event => this.onWatched(event.data));
		}

		return this.channel;

	}

	/**
	 * La relecture faite par un autre onglet du même poste, qui vaut pour celui-ci : un changement lu repousse la sienne,
	 * et un écran sans poste compare les autres postes relus. Un onglet caché l'ignore, il relit à son retour, et un
	 * onglet qui partage un poste ouvert garde le minuteur de son partage.
	 */
	static onWatched(data) {

		const context = SellingMarketDevice.getContext();

		if(
			SellingMarketDeviceQueue.isMessage(data, context) === false ||
			document.visibilityState === 'hidden'
		) {
			return;
		}

		if(typeof data.last === 'number') {

			if(data.last !== this.last) {
				this.activeAt = Date.now();
			}

			this.last = data.last;

			const delay = this.getChangesDelay();

			if(this.changesTimer !== null && delay !== null) {
				this.planChanges(context, delay + this.WATCH_MARGIN);
			}

			return;

		}

		if(
			Array.isArray(data.others) === false ||
			this.watching === false
		) {
			return;
		}

		this.watchedAt = Date.now();

		this.compare(context, data.others, data.sales);

	}

	/**
	 * « Transférer à un autre poste de caisse », confirmé : la vente se fige, part au poste `target`, et s'efface de
	 * l'appareil une fois prise. Sans réponse, elle attend le réseau, et repart à chaque partage (retry()).
	 */
	static transfer(context, id, revision, target, ofSeller) {

		this.inflight.add(id);

		return SellingMarketDeviceStore.read(context)
			.then(entry => {

				if(entry === null || entry.state !== 'open') {
					return null;
				}

				return SellingMarketDeviceStore.applyDraft(context, id, draft => (draft.revision === revision) ?
					{draft: {...draft, transferring: {target: target, ofSeller: ofSeller}}} :
					{refused: 'MarketDeviceDraft::transfer.changed'})
					.then(draft => (draft === null || draft.refused !== undefined) ? null : this.send(context, entry, draft));

			})
			.finally(() => {
				this.inflight.delete(id);
				return SellingMarketDevice.render(context);
			});

	}

	/**
	 * Posé en onrender sur « Transférer sur cet appareil », dans la lecture de la vente d'un poste de caisse qui se
	 * tait : le serveur ne sait pas quel appareil lit, et le bouton se montre à celui qui tient un poste ouvert sur ce
	 * marché, autre que celui de la vente (`data-device`). Il ne lève jamais, une exception y ferait tomber les
	 * onrender suivants de la page.
	 */
	static showPull(node) {

		const context = SellingMarketDevice.getContext();

		if(context === null) {
			return;
		}

		// Le poste se lit dans la base de l'appareil : la page entière rend le bouton avant le premier dessin de la caisse
		Promise.resolve()
			.then(() => SellingMarketDeviceStore.read(context))
			.then(entry => node.classList.toggle('hide', this.isOpen(entry) === false || entry.id === parseInt(node.dataset.device)))
			.catch(() => null);

	}

	/**
	 * « Transférer sur cet appareil » : le serveur passe au poste de l'appareil la vente que nomme le bouton
	 * (`data-market-device-pull`, `data-revision`, et `data-closing` quand la vente est ouverte depuis la clôture). Prise, elle s'écrit sur l'appareil comme une vente reçue, le partage
	 * qui la prend part aussitôt, et elle s'ouvre, devenue celle de l'appareil. Refusée, la chaîne d'erreur l'a dit ; sans
	 * réponse, le geste dit qu'il attend le réseau, et si le serveur l'a prise quand même, le partage suivant la livre.
	 * Un appareil dont le poste s'est fermé depuis l'affichage du bouton demande quand même : le refus du serveur le dit.
	 */
	static pull(context, node) {

		const line = parseInt(node.dataset.marketDevicePull);

		return SellingMarketDeviceStore.read(context).then(entry => {

			const query = SellingMarketDeviceSend.query(node);

			return query
				.url('/selling/marketDevice:doPullDraft')
				.body({
					market: context.market,
					key: entry?.key ?? '',
					draft: line,
					revision: parseInt(node.dataset.revision),
					...(node.dataset.closing === '1' ? {closing: 1} : {})
				})
				.fetch()
				.then(
					json => {

						SellingMarketDeviceSend.setNetwork(true);

						if(json.pulled !== true) {
							return null;
						}

						return this.receivePulled(context, line, json.received);

					},
					() => {

						const answered = (SellingMarketDeviceSend.isUnanswered(query) === false);

						SellingMarketDeviceSend.setNetwork(answered);

						if(answered === false) {
							SellingMarketDevice.showNetwork(node);
						}

						return null;

					}
				);

		});

	}

	/**
	 * La vente que le serveur vient de passer au poste, écrite sur l'appareil puis ouverte. Sans `received`, la demande
	 * était un renvoi et un partage l'a déjà livrée : elle se retrouve par la ligne du serveur qu'elle a prise.
	 */
	static receivePulled(context, line, received) {

		const stored = (received === null) ? Promise.resolve(null) : this.store(context, received).then(id => {

			if(id !== null) {
				Lime.Alert.showToast({
					message: received.message,
					icon: SellingMarketDeviceSale.getToastIcon()
				});
			}

			return id;

		});

		return stored
			.then(id => (id !== null) ? id : SellingMarketDeviceStore.getDrafts(context).then(drafts => drafts.find(draft => draft.transfer === line)?.id ?? null))
			.then(id => {

				// Le partage prend la ligne sans attendre son minuteur : le poste qui se taisait ne la retrouve plus à son retour
				clearTimeout(this.timer);

				return this.run(context).then(() => id);

			})
			.then(id => {

				if(id === null) {
					return SellingMarketDevice.render(context);
				}

				// La lecture ouverte dans un panneau le quitte avant que l'adresse de la vente s'écrive
				return ((SellingMarketDeviceSale.getScreen() !== null) ? SellingMarketDevice.closePanel() : Promise.resolve())
					.then(() => SellingMarketDeviceSale.showWhenReady(context, {draft: id}));

			});

	}

	/** Les ventes qui attendent le réseau pour partir à un autre poste de caisse, renvoyées avant le partage. */
	static retry(context, entry) {

		return SellingMarketDeviceStore.getDrafts(context).then(drafts => drafts
			.filter(draft => SellingMarketDeviceDraft.isTransferring(draft) && this.inflight.has(draft.id) === false)
			.reduce((previous, draft) => previous.then(() => {

				this.inflight.add(draft.id);

				return this.send(context, entry, draft).finally(() => this.inflight.delete(draft.id));

			}), Promise.resolve()));

	}

	/**
	 * Le transfert de la vente `draft` envoyé. Pris, la vente s'efface ; refusé, la chaîne d'erreur l'a dit, et la vente
	 * se rouvre aux gestes ; sans réponse, elle reste figée.
	 */
	static send(context, entry, draft) {

		const query = SellingMarketDeviceSend.query();

		return Promise.resolve()
			.then(() => query
				.url('/selling/marketDevice:doTransferDraft')
				.body({
					market: context.market,
					key: entry.key,
					target: draft.transferring.target,
					draft: JSON.stringify(this.getBody(draft, false))
				})
				.fetch())
			.then(
				json => {

					SellingMarketDeviceSend.setNetwork(true);

					if(json.transferred !== true) {
						return this.cancel(context, draft);
					}

					return SellingMarketDeviceStore.deleteDraft(context, draft.id, draft.revision).then(deleted => {

						if(deleted) {
							Lime.Alert.showToast({
								message: json.message,
								icon: SellingMarketDeviceSale.getToastIcon()
							});
						}

					});

				},
				() => {

					const answered = (SellingMarketDeviceSend.isUnanswered(query) === false);

					SellingMarketDeviceSend.setNetwork(answered);

					return answered ? this.cancel(context, draft) : null;

				}
			);

	}

	/** Le transfert refusé : la vente redevient une vente en cours comme une autre. */
	static cancel(context, draft) {

		return SellingMarketDeviceStore.applyDraft(context, draft.id, current => (current.revision === draft.revision) ?
			{draft: {...current, transferring: null}} :
			{refused: 'MarketDeviceDraft::transfer.changed'});

	}

}
