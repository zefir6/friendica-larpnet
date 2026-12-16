// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

// Larpnet: photo/file upload for the post, comment and compose editors.
// Replaces view/js/dropzone-factory.js for this theme (see head.tpl).
//
// Uploads show as a row of square thumbnails under the text (progress,
// done, error), never as BBCode in the text box. Each finished upload
// keeps its BBCode in a hidden `larpnet_media[]` field inside its
// thumbnail, so whatever sends the form (post, preview, comment, compose
// page) sends it too, and mod/item.php appends it to the body. Removing a
// thumbnail removes its field. The send buttons wait while uploads run.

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

	// Every editor dropzone on the page, to clear them after a comment is sent.
	const allDropzones = [];

	function bbcodeFromResponse(serverResponse) {
		if (typeof serverResponse === "object" && serverResponse !== null) {
			if (serverResponse.ok) {
				return "[attachment]" + window.location.protocol + "//" + window.location.host + "/attach/" + serverResponse.id + "[/attachment]";
			}
			return null;
		}
		const bbcode = String(serverResponse).trim();
		return bbcode.startsWith("[") ? bbcode : null;
	}

	function clearAll(dz) {
		dz.files.slice().forEach(function (file) {
			dz.removeFile(file);
		});
	}

	// Keep the form's send buttons disabled while files are still uploading,
	// so a post can't go out without its photos.
	function updateBusy(dz) {
		const form = dz.element.closest("form");
		if (!form) {
			return;
		}
		const busy = dz.getQueuedFiles().length + dz.getUploadingFiles().length + dz.getAcceptedFiles().filter((f) => f.status === Dropzone.ADDED).length > 0;
		form.querySelectorAll('button[type="submit"]').forEach(function (button) {
			if (busy && !button.disabled) {
				button.disabled = true;
				button.dataset.lpUploadBusy = "1";
			} else if (!busy && button.dataset.lpUploadBusy) {
				button.disabled = false;
				delete button.dataset.lpUploadBusy;
			}
		});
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
			init: function () {
				this.on("addedfile", function (file) {
					const preview = file.previewElement;
					preview.classList.add(/^image\//.test(file.type) ? "lp-upload-image" : "lp-upload-file");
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
					setTimeout(function () {
						updateBusy(dz);
					}, 0);
				});

				this.on("processing", function (file) {
					this.options.url = /^image\//.test(file.type) ? "/media/photo/upload?album=" : "/media/attachment/upload?response=json";
				});

				this.on("success", function (file, serverResponse) {
					const bbcode = bbcodeFromResponse(serverResponse);
					if (!bbcode) {
						file.previewElement.classList.remove("dz-success");
						file.previewElement.classList.add("dz-error");
						file.previewElement.querySelector(".lp-upload-error").textContent = dzStrings.dictResponseError.replace("{{statusCode}}", "").trim();
						return;
					}
					const field = document.createElement("input");
					field.type = "hidden";
					field.name = "larpnet_media[]";
					field.value = bbcode;
					file.previewElement.appendChild(field);
					file.lpText = bbcode;
					if (textareaElementId === "profile-jot-text" && typeof window.formModified !== "undefined") {
						window.formModified = true;
					}
				});

				this.on("complete", function () {
					updateBusy(dz);
				});

				this.on("removedfile", function () {
					if (dz.files.length === 0) {
						strip.classList.remove("lp-upload-strip-active");
					}
					updateBusy(dz);
				});
			},
		});

		const form = element.closest("form");
		if (form) {
			// The post editor resets its form after sending.
			form.addEventListener("reset", function () {
				setTimeout(function () {
					clearAll(dz);
				}, 0);
			});
		}
		allDropzones.push(dz);

		return dz;
	};

	// Comments are sent with $.post('item', $form.serialize()) and the form is
	// only emptied, not reset: clear the thumbnails whose BBCode went out.
	$(document).ajaxSuccess(function (event, xhr, settings, data) {
		if (settings.url !== "item" || typeof settings.data !== "string" || /(^|&)preview=1(&|$)/.test(settings.data)) {
			return;
		}
		if (data && data.success === false) {
			return;
		}
		allDropzones.forEach(function (dz) {
			const sent = dz.files.some(function (file) {
				return file.lpText && settings.data.indexOf(encodeURIComponent(file.lpText).replace(/%20/g, "+")) >= 0;
			});
			if (sent) {
				clearAll(dz);
			}
		});
	});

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

	// Add something already on the server (picked in the "Add file" tab) as a
	// thumbnail, the same way as a finished upload. False when the editor has
	// no dropzone, so the caller can fall back to putting the BBCode in the text.
	this.addExisting = function (dropSelector, bbcode, thumbUrl, name, isImage) {
		const element = $(dropSelector).get(0);
		const dz = element && element.dropzone;
		if (!dz || !bbcode) {
			return false;
		}
		const file = {
			name: name || "",
			size: 0,
			type: isImage ? "image/jpeg" : "application/octet-stream",
			status: Dropzone.SUCCESS,
			accepted: true,
			upload: { progress: 100, total: 0, bytesSent: 0 },
		};
		dz.files.push(file);
		dz.emit("addedfile", file);
		if (thumbUrl) {
			dz.emit("thumbnail", file, thumbUrl);
		}
		dz.emit("success", file, bbcode);
		dz.emit("complete", file);
		return true;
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
