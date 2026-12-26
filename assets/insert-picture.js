/**
 * D-1595: the parcel insert as one picture through the label module's print dialog to the print service, as the postage label
 * (D-1517, taxmodLabel62.runPicture). The browser draws what insert() lays out as a page: the same words and codes, the text
 * shrinking until one sheet holds it. Without a workplace printer, or a label module without runPicture, the old page prints.
 */
(function () {
	'use strict';

	var DPI = 300;
	var PX = DPI / 25.4;
	var PT = 25.4 / 72;
	var SANS = 'sans-serif';
	var SIGN = '"Dancing Script", cursive';

	function image(source) {
		return new Promise(function (done, failed) {
			var picture = new Image();
			picture.onload = function () { done(picture); };
			picture.onerror = function () { failed(new Error('QR')); };
			picture.src = source;
		});
	}

	// Words to lines no wider than width; a word longer than a line (a web address) breaks anywhere, as overflow-wrap does.
	function wrap(context, text, width) {
		var lines = [];
		var line = '';

		text.split(/\s+/).filter(Boolean).forEach(function (word) {
			var tried = line === '' ? word : line + ' ' + word;

			if (context.measureText(tried).width <= width) {
				line = tried;
				return;
			}

			if (line !== '') {
				lines.push(line);
			}

			line = '';

			while (context.measureText(word).width > width) {
				var cut = word.length - 1;

				while (cut > 1 && context.measureText(word.slice(0, cut)).width > width) {
					cut--;
				}

				lines.push(word.slice(0, cut));
				word = word.slice(cut);
			}

			line = word;
		});

		if (line !== '') {
			lines.push(line);
		}

		return lines;
	}

	// One pass at one font size: draws when context is given, and answers the height used in mm.
	function layout(context, parts, codes, size, draw) {
		var pad = parts.format === 'label' ? [4.5, 3] : [8, 8];
		var inner = parts.width - 2 * pad[1];
		var code = parts.format === 'label' ? 18 : 30;
		var y = pad[0];
		var line = size * PT * 1.3;
		var floatBottom = 0;

		function font(scale, weight, family) {
			context.font = (weight || '') + ' ' + (size * scale * PT * PX).toFixed(1) + 'px ' + (family || SANS);
		}

		function text(content, scale, weight, family, indent, bullet) {
			font(scale, weight, family);
			var height = line * scale * (family === SIGN ? 1.1 / 1.3 : 1);
			var left = pad[1] + (indent || 0);
			var width = (y < floatBottom ? inner - code - 1 : inner) - (indent || 0);

			wrap(context, content, width * PX).forEach(function (row, index) {
				if (draw) {
					context.fillText(row, left * PX, (y + height * 0.8) * PX);

					if (bullet && index === 0) {
						context.fillText('•', (left - size * PT * 0.9) * PX, (y + height * 0.8) * PX);
					}
				}

				y += height;
				width = (y < floatBottom ? inner - code - 1 : inner) - (indent || 0);
			});
		}

		function floated(picture) {
			if (draw) {
				context.drawImage(picture, (pad[1] + inner - code) * PX, y * PX, code * PX, code * PX);
			}

			floatBottom = y + code + 0.3 * size * PT;
		}

		function gap(em) {
			y += em * size * PT;
		}

		// D-1690: one QR code per item's instructions; the first stands at the top, the others each beside its own text.
		floated(codes[0]);
		text(parts.thanks, 1.2, 'bold');
		gap(0.4);
		parts.items.forEach(function (item) { text(item, 1, '', SANS, 1.2 * size * PT, true); });
		gap(0.4);
		parts.codes.forEach(function (entry, index) {
			if (index > 0) {
				y = Math.max(y, floatBottom);
				floated(codes[index]);
			}

			text(entry.text, 1);
			text(entry.address, 1, 'bold');
			gap(0.4);
		});

		text(parts['private'], 0.8);
		text(parts.reference, 0.8);
		gap(0.4);
		text(parts.enjoy, 1.6, '600', SIGN);
		text(parts.sign, 1.6, '600', SIGN);

		return Math.max(y, floatBottom) + pad[0];
	}

	// Pure black and white, as the postage label: grey edges are dithered by the thermal printer and blur the codes.
	function blackAndWhite(canvas) {
		var context = canvas.getContext('2d');
		var data = context.getImageData(0, 0, canvas.width, canvas.height);

		for (var i = 0; i < data.data.length; i += 4) {
			var dark = data.data[i] + data.data[i + 1] + data.data[i + 2] < 384;
			data.data[i] = data.data[i + 1] = data.data[i + 2] = dark ? 0 : 255;
			data.data[i + 3] = 255;
		}

		context.putImageData(data, 0, 0);
	}

	function picture(parts) {
		return Promise.all([
			Promise.all(parts.codes.map(function (entry) { return image(entry.code); })),
			document.fonts && document.fonts.load ? document.fonts.load('600 20px "Dancing Script"').catch(function () {}) : null,
		]).then(function (loaded) {
			var codes = loaded[0];
			var canvas = document.createElement('canvas');
			canvas.width = Math.round(parts.width * PX);
			canvas.height = Math.round(parts.height * PX);
			var context = canvas.getContext('2d');
			var size = parts.format === 'label' ? 8 : 11;

			// One sheet, always: the text shrinks until it fits, as insert() does.
			while (layout(context, parts, codes, size, false) > parts.height && size > 5) {
				size -= 0.5;
			}

			context.fillStyle = '#fff';
			context.fillRect(0, 0, canvas.width, canvas.height);
			context.fillStyle = '#000';
			layout(context, parts, codes, size, true);
			blackAndWhite(canvas);
			// The job's name in the print service's list (D-1595): not «Porto».
			canvas.jobName = parts.title || '';

			return canvas;
		});
	}

	function address(target) {
		if (target.tagName === 'FORM') {
			return target.action + '?' + new URLSearchParams(new FormData(target)).toString();
		}

		return target.href;
	}

	// Matrix no. 4: the row's button and the bar's «Print inserts …» print through this one function. fallback: the page in a new
	// window where the print service cannot (the row); the bar passes none — after the first await a browser blocks new windows,
	// so the label module prints the picture in the browser instead, and a failure comes back to say per row.
	function printInsert(page, fallback) {
		return fetch(page + '&as=picture', { credentials: 'same-origin' }).then(function (response) {
			if (!response.ok) {
				throw new Error(response.statusText);
			}

			return response.json();
		}).then(picture).then(function (canvas) {
			return taxmodLabel62.runPicture(canvas, '', { title: canvas.jobName, fallback: fallback || function () { return false; } });
		});
	}

	window.taxebayPrintInsert = function (page) {
		if (!window.taxmodLabel62 || typeof taxmodLabel62.runPicture !== 'function') {
			return Promise.reject(new Error('taxmodLabel62'));
		}

		return printInsert(page, null);
	};

	function start(target, event) {
		if (!window.taxmodLabel62 || typeof taxmodLabel62.runPicture !== 'function') {
			return;
		}

		event.preventDefault();
		var page = address(target);

		// Without a workplace printer the old page prints, in the size it was made for.
		printInsert(page, function () { return window.open(page, '_blank') !== null; }).catch(function () {
			window.open(page, '_blank');
		});
	}

	document.addEventListener('click', function (event) {
		var link = event.target.closest('a[data-taxebay-insert]');

		if (link) {
			start(link, event);
		}
	});

	document.addEventListener('submit', function (event) {
		var form = event.target.closest('form[data-taxebay-insert]');

		if (form) {
			start(form, event);
		}
	});
}());
