/**
 * La zone où le stagiaire signe au doigt (`DateSignatureUi::getPad()`). Les traits se notent en millièmes
 * de la zone, 1000 de large sur 300 de haut, que `DateSignatureUi::getSvg()` redessine à l'identique :
 * « x,y x,y;x,y » dans le champ `strokes`. Un point ne s'ajoute qu'à 6 millièmes du précédent, ce qui
 * garde une signature sous la longueur que le serveur admet. Zone vide, le champ reste vide et le nom
 * en écriture manuscrite fait la signature.
 */
class LearningSignaturePad {

	static WIDTH = 1000;
	static HEIGHT = 300;
	static STEP = 6;

	static init() {

		qsa('[data-signature-pad]:not([data-signature-ready])', pad => {

			pad.dataset.signatureReady = '1';

			const canvas = pad.qs('canvas');
			const form = pad.closest('form');
			const input = form.qs('input[name="strokes"]');
			const strokes = [];
			let current = null;

			const resize = () => {

				const ratio = window.devicePixelRatio || 1;

				canvas.width = canvas.clientWidth * ratio;
				canvas.height = canvas.clientHeight * ratio;

				LearningSignaturePad.draw(canvas, strokes);

			};

			const point = (event) => {

				const rect = canvas.getBoundingClientRect();

				return [
					Math.max(0, Math.min(LearningSignaturePad.WIDTH, Math.round((event.clientX - rect.left) / rect.width * LearningSignaturePad.WIDTH))),
					Math.max(0, Math.min(LearningSignaturePad.HEIGHT, Math.round((event.clientY - rect.top) / rect.height * LearningSignaturePad.HEIGHT)))
				];

			};

			canvas.addEventListener('pointerdown', event => {

				event.preventDefault();
				canvas.setPointerCapture(event.pointerId);

				current = [point(event)];
				strokes.push(current);

				pad.classList.add('learning-signature-pad-drawn');
				LearningSignaturePad.draw(canvas, strokes);

			});

			canvas.addEventListener('pointermove', event => {

				if(current === null) {
					return;
				}

				const [x, y] = point(event);
				const [lastX, lastY] = current[current.length - 1];

				if(Math.hypot(x - lastX, y - lastY) < LearningSignaturePad.STEP) {
					return;
				}

				current.push([x, y]);
				LearningSignaturePad.draw(canvas, strokes);

			});

			const end = () => {

				if(current === null) {
					return;
				}

				current = null;
				input.value = strokes.map(stroke => stroke.map(([x, y]) => x +','+ y).join(' ')).join(';');

			};

			canvas.addEventListener('pointerup', end);
			canvas.addEventListener('pointercancel', end);

			form.qs('[data-signature-clear]').addEventListener('click', () => {

				strokes.length = 0;
				input.value = '';

				pad.classList.remove('learning-signature-pad-drawn');
				LearningSignaturePad.draw(canvas, strokes);

			});

			new ResizeObserver(resize).observe(canvas);

		});

	}

	static draw(canvas, strokes) {

		const context = canvas.getContext('2d');
		const scaleX = canvas.width / LearningSignaturePad.WIDTH;
		const scaleY = canvas.height / LearningSignaturePad.HEIGHT;

		context.clearRect(0, 0, canvas.width, canvas.height);
		context.lineWidth = 10 * scaleX;
		context.lineCap = 'round';
		context.lineJoin = 'round';
		context.strokeStyle = '#1d3a6b';

		strokes.forEach(stroke => {

			context.beginPath();
			context.moveTo(stroke[0][0] * scaleX, stroke[0][1] * scaleY);

			stroke.forEach(([x, y]) => context.lineTo(x * scaleX, y * scaleY));

			if(stroke.length === 1) {
				context.lineTo(stroke[0][0] * scaleX + 0.1, stroke[0][1] * scaleY);
			}

			context.stroke();

		});

	}

}

document.addEventListener('navigation.wakeup', () => LearningSignaturePad.init());
