// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

// Larpnet: photo/file upload for the post, comment and compose editors.
// Replaces view/js/dropzone-factory.js for this theme (see head.tpl).
//
// The post text stays the single source of truth: an upload puts a short
// placeholder into the text and replaces it with the BBCode the server
// answers. What changed from upstream is how it looks: a row of square
// thumbnails under the text (progress, done, error) instead of Dropzone's
// default white cards, each with a remove button that also takes its
// BBCode out of the text, and they stay until the text no longer has them
// (posted, reset, or deleted by hand) instead of vanishing after 5 s.

Dropzone.autoDiscover = false;

var DzFactory = function (max_imagesize) {
	const previewTemplate =
		'<div class="lp-upload">' +
		'<div class="lp-upload-thumb">' +
		'<img data-dz-thumbnail alt="" />' +
		'<i class="ri ri-file-3-line lp-upload-fileicon" aria-hidden="true"></i>' +
		'</div>' +
		'<div class="lp-upload-progress"><span data-dz-uploadprogress></span></div>' +
		'<div class="lp-upload-state lp-upload-ok"><i class="ri ri-check-line" aria-hidden="true"></i></div>' +
		'<div class="lp-upload-state lp-upload-fail"><i class="ri ri-error-warning-line" aria-hidden="true"></i></div>' +
		'<button type="button" class="lp-upload-remove"><i class="ri ri-close-line" aria-hidden="true"></i></button>' +
		'<div class="lp-upload-name" data-dz-name></div>' +
		'<div class="lp-upload-error" data-dz-errormessage></div>' +
		'</div>';

	function textareaOf(id) {
		return document.getElementById(id);
	}

	// Replace `search` in the textarea with `replacement`, keeping the caret
	// where the user had it. Returns false when `search` is not there.
	function replaceInText(textarea, search, replacement) {
		const at = textarea.value.indexOf(search);
		if (at < 0) {
			return false;
		}
		let caretStart = textarea.selectionStart;
		let caretEnd = textarea.selectionEnd;
		const delta = replacement.length - search.length;
		textarea.setRangeText(replacement, at, at + search.length, "preserve");
		if (caretStart >= at + search.length) {
			caretStart += delta;
			caretEnd += delta;
			textarea.selectionStart = caretStart;
			textarea.selectionEnd = caretEnd;
		}
		$(textarea).trigger("change");
		return true;
	}

	// Take an upload's text (and the line break we added after it) out.
	function removeFromText(textarea, text) {
		if (!text) {
			return;
		}
		if (!replaceInText(textarea, text + "\n", "")) {
			replaceInText(textarea, text, "");
		}
	}

	function placeholderFor(file, textarea) {
		const base = file.name.replace(/[\[\]\n]/g, "");
		let placeholder = "[!upload-" + base + "]";
		let n = 2;
		while (textarea.value.indexOf(placeholder) >= 0) {
			placeholder = "[!upload-" + base + " (" + n++ + ")]";
		}
		return placeholder;
	}

	function bbcodeFromResponse(serverResponse) {
		if (typeof serverResponse === "object" && serverResponse !== null) {
			if (serverResponse.ok) {
				return "[attachment]" + window.location.protocol + "//" + window.location.host + "/attach/" + serverResponse.id + "[/attachment]";
			}
			return null;
		}
		return String(serverResponse).trim();
	}

	this.createDropzone = function (dropSelector, textareaElementId) {
		const element = $(dropSelector).get(0);
		if (!element) {
			return null;
		}
		if (element.dropzone) {
			return element.dropzone;
		}

		element.classList.add("lp-dz");
		let strip = element.querySelector(":scope > .lp-upload-strip");
		if (!strip) {
			strip = document.createElement("div");
			strip.className = "lp-upload-strip";
			element.appendChild(strip);
		}

		const dz = new Dropzone(element, {
			paramName: "userfile",
			maxFilesize: max_imagesize, // MB
			url: "/media/photo/upload?album=",
			acceptedFiles: "image/*,video/*,audio/*,application/*",
			clickable: true,
			previewsContainer: strip,
			previewTemplate: previewTemplate,
			thumbnailWidth: 192,
			thumbnailHeight: 192,
			thumbnailMethod: "crop",
			dictDefaultMessage: dzStrings.dictDefaultMessage,
			dictFallbackMessage: dzStrings.dictFallbackMessage,
			dictFallbackText: dzStrings.dictFallbackText,
			dictFileTooBig: dzStrings.dictFileTooBig,
			dictInvalidFileType: dzStrings.dictInvalidFileType,
			dictResponseError: dzStrings.dictResponseError,
			dictCancelUpload: dzStrings.dictCancelUpload,
			dictUploadCanceled: dzStrings.dictUploadCanceled,
			dictCancelUploadConfirmation: dzStrings.dictCancelUploadConfirmation,
			dictRemoveFile: dzStrings.dictRemoveFile,
			dictMaxFilesExceeded: dzStrings.dictMaxFilesExceeded,
			accept: function (file, done) {
				const textarea = textareaOf(textareaElementId);
				if (textarea && textarea.setRangeText) {
					file.lpText = placeholderFor(file, textarea);
					const before = textarea.value.substring(0, textarea.selectionStart);
					const lead = before === "" || before.endsWith("\n") ? "" : "\n";
					textarea.setRangeText(lead + file.lpText + "\n", textarea.selectionStart, textarea.selectionEnd, "end");
					$(textarea).trigger("change");
				}
				done();
			},
			init: function () {
				this.on("addedfile", function (file) {
					const preview = file.previewElement;
					const isImage = /^image\//.test(file.type);
					preview.classList.add(isImage ? "lp-upload-image" : "lp-upload-file");
					preview.title = file.name;
					const remove = preview.querySelector(".lp-upload-remove");
					remove.title = dzStrings.dictRemoveFile;
					remove.setAttribute("aria-label", dzStrings.dictRemoveFile + ": " + file.name);
					remove.addEventListener("click", function (e) {
						e.preventDefault();
						e.stopPropagation();
						dz.removeFile(file);
					});
					strip.classList.add("lp-upload-strip-active");
				});

				this.on("processing", function (file) {
					this.options.url = /^image\//.test(file.type) ? "/media/photo/upload?album=" : "/media/attachment/upload?response=json";
				});

				this.on("success", function (file, serverResponse) {
					const textarea = textareaOf(textareaElementId);
					const bbcode = bbcodeFromResponse(serverResponse);
					if (!bbcode) {
						removeFromText(textarea, file.lpText);
						file.lpText = null;
						file.previewElement.classList.add("dz-error");
						file.previewElement.querySelector(".lp-upload-error").textContent = dzStrings.dictResponseError.replace("{{statusCode}}", "");
						return;
					}
					if (textarea && file.lpText && replaceInText(textarea, file.lpText, bbcode)) {
						file.lpText = bbcode;
					} else if (textarea) {
						// The placeholder was deleted meanwhile: add the upload at the caret.
						textarea.focus();
						document.execCommand("insertText", false, bbcode + "\n");
						file.lpText = bbcode;
					}
				});

				this.on("error", function (file) {
					const textarea = textareaOf(textareaElementId);
					if (textarea) {
						removeFromText(textarea, file.lpText);
					}
					file.lpText = null;
				});

				this.on("removedfile", function (file) {
					const textarea = textareaOf(textareaElementId);
					if (textarea && file.lpText && !file.lpSilent) {
						removeFromText(textarea, file.lpText);
					}
					if (dz.files.length === 0) {
						strip.classList.remove("lp-upload-strip-active");
					}
				});
			},
		});

		// Drop thumbnails whose text is gone (post sent, form reset, deleted by hand).
		const sync = function () {
			const textarea = textareaOf(textareaElementId);
			if (!textarea) {
				return;
			}
			dz.files.slice().forEach(function (file) {
				if (file.status === Dropzone.SUCCESS && file.lpText && textarea.value.indexOf(file.lpText) < 0) {
					file.lpSilent = true;
					dz.removeFile(file);
				}
			});
		};
		dz.lpSync = sync;
		$(element).on("input focusin", "textarea", sync);
		const form = element.closest("form");
		if (form) {
			form.addEventListener("reset", function () {
				setTimeout(function () {
					dz.files.slice().forEach(function (file) {
						file.lpSilent = true;
						dz.removeFile(file);
					});
				}, 0);
			});
		}

		return dz;
	};

	this.copyPaste = function (event, dz) {
		const clipboard = event.clipboardData || (event.originalEvent && event.originalEvent.clipboardData);
		if (!clipboard || !dz) {
			return;
		}
		Array.from(clipboard.items).forEach((item) => {
			if (item.kind === "file") {
				dz.addFile(item.getAsFile());
			}
		});
	};

	this.setupDropzone = function (dropSelector, textareaElementId) {
		const self = this;
		const element = $(dropSelector).get(0);
		if (!element) {
			return null;
		}
		const fresh = !element.dropzone;
		const dropzone = this.createDropzone(dropSelector, textareaElementId);
		if (fresh && dropzone) {
			$(dropSelector).on("paste", function (event) {
				self.copyPaste(event, dropzone);
			});
		}
		return dropzone;
	};

	// Open the file picker of an editor's dropzone, offering photos and videos
	// first (on phones: camera and gallery).
	this.pickPhotos = function (dropSelector) {
		const element = $(dropSelector).get(0);
		const dz = element && element.dropzone;
		if (!dz || !dz.hiddenFileInput) {
			return;
		}
		const input = dz.hiddenFileInput;
		const accept = input.getAttribute("accept");
		input.setAttribute("accept", "image/*,video/*");
		input.click();
		setTimeout(function () {
			if (accept) {
				input.setAttribute("accept", accept);
			}
		}, 1000);
	};
};
