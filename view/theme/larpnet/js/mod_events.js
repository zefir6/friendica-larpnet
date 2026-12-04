// SPDX-FileCopyrightText: 2010-2024 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

// @license magnet:?xt=urn:btih:0b31508aeb0634b347b8270c7bee4d411b5d4109&dn=agpl-3.0.txt AGPLv3-or-later
/**
 * @file view/theme/frio/js/mod_events.js
 * Initialization of the fullCalendar and format the output.
 */

$(document).ready(function () {
	let $body = $("body");

	// start the fullCalendar
	$("#events-calendar").fullCalendar({
		firstDay: aStr.firstDay,
		monthNames: aStr["monthNames"],
		monthNamesShort: aStr["monthNamesShort"],
		dayNames: aStr["dayNames"],
		dayNamesShort: aStr["dayNamesShort"],
		allDayText: aStr.allday,
		noEventsMessage: aStr.noevent,
		buttonText: {
			today: aStr.today,
			month: aStr.month,
			week: aStr.week,
			day: aStr.day,
		},
		events: calendar_api,
		header: {
			left: "",
			//	center: 'title',
			right: "",
		},
		timeFormat: "H:mm",
		eventClick: function (calEvent, jsEvent, view) {
			showEvent(calEvent.id);
		},
		loading: function (isLoading, view) {
			if (!isLoading) {
				$("td.fc-day").dblclick(function () {
					addToModal("calendar/event/new?start=" + $(this).data("date"));
				});
			}
		},
		defaultView: aStr.defaultView,
		aspectRatio: 1,
		eventRender: function (event, element, view) {
			switch (view.name) {
				case "month": {
					// larpnet: a small round thumbnail of the event picture, if any
					var thumb = larpnetEventImageUrl(event.desc);
					element
						.find(".fc-title")
						.html(
							(thumb ? "<img class='larpnet-fc-thumb' src='" + larpnetEscapeAttr(thumb) + "' alt=''>" : "") +
								"<span class='item-desc'>{2}</span>".format(
									event.item["author-avatar"],
									event.item["author-name"],
									event.title,
									event.desc,
									event.location,
								),
						);
					if (thumb) {
						element.addClass("larpnet-fc-has-thumb");
					}
					break;
				}
				case "agendaWeek":
					if (event.item["author-name"] == null) return;
					element
						.find(".fc-title")
						.html(
							"<img src='{0}' style='height:12px; width:12px'>{1}<p>{2}</p><p>{3}</p>".format(
								event.item["author-avatar"],
								event.item["author-name"],
								event.desc,
								htmlToText(event.location),
							),
						);
					break;
				case "agendaDay":
					if (event.item["author-name"] == null) return;
					element
						.find(".fc-title")
						.html(
							"<img src='{0}' style='height:24px;width:24px'>{1}<p>{2}</p><p>{3}</p>".format(
								event.item["author-avatar"],
								event.item["author-name"],
								event.desc,
								htmlToText(event.location),
							),
						);
					break;
				case "listMonth":
					element.find(".fc-list-item-title").html(formatListViewEvent(event));
					break;
			}
		},
		eventAfterRender: function (event, element) {
			$(element).popover({
				content: eventHoverHtmlContent(event),
				container: "body",
				html: true,
				trigger: "hover",
				placement: "auto",
				template:
					'<div class="popover hovercard event-card"><div class="arrow"></div><div class="popover-content hovercard-content"></div></div>',
				sanitizeFn: function (content) {
					return DOMPurify.sanitize(content);
				},
			});
		},
	});

	// echo the title
	var view = $("#events-calendar").fullCalendar("getView");
	$("#fc-title").text(view.title);

	// show event popup
	var hash = location.hash.split("-");
	if (hash.length == 2 && hash[0] == "#link") showEvent(hash[1]);

	// event_edit

	// Go to the permissions tab if the checkbox is checked.
	$body
		.on("click", "#id_share", function () {
			if ($("#id_share").is(":checked") && !$("#id_share").attr("disabled")) {
				$("#acl-wrapper").show();
				$("a#event-perms-lnk").parent("li").show();
				toggleEventNav("a#event-perms-lnk");
				eventAclActive();
			} else {
				$("#acl-wrapper").hide();
				$("a#event-perms-lnk").parent("li").hide();
			}
		})
		.trigger("change");

	// Disable the finish time input if the user disable it.
	$body
		.on("change", "#id_nofinish", function () {
			enableDisableFinishDate();
		})
		.trigger("change");

	// JS for the permission section.
	$("#contact_allow, #contact_deny, #circle_allow, #circle_deny")
		.change(function () {
			var selstr;
			$(
				"#contact_allow option:selected, #contact_deny option:selected, #circle_allow option:selected, #circle_deny option:selected",
			).each(function () {
				selstr = $(this).html();
				$("#jot-public").hide();
			});
			if (selstr == null) {
				$("#jot-public").show();
			}
		})
		.trigger("change");

	// Change the event nav menu.tabs on click.
	$body.on("click", "#event-nav > li > a", function (e) {
		e.preventDefault();
		toggleEventNav(this);
	});

	// This is experimental. We maybe can make use of it to inject
	// some js code while the event modal opens.
	//$body.on('show.bs.modal', function () {
	//	enableDisableFinishDate();
	//});

	// Clear some elements (e.g. the event-preview container) when
	// selecting a event nav link so it don't appear more than once.
	$body.on("click", "#event-nav a", function (e) {
		$("#event-preview").empty();
		e.preventDefault();
	});

});

// ---------------------------------------------------------------- larpnet
// Event pictures. The picture is the first [url=..][img=..]..[/img][/url]
// (or bare [img]) of the description -- what /media/photo/upload returns --
// so it needs no schema change, shows on the event post and federates.

// The leading picture BBCode of a description, or null.
var LARPNET_EVENT_IMAGE_RE = /^\s*(\[url=[^\]]*\]\s*)?\[img(?:=([^\]]+))?\]([^\[]*)\[\/img\](\s*\[\/url\])?\s*/i;
// Any picture anywhere in it (the calendar cover also uses older events' inline images).
var LARPNET_ANY_IMAGE_RE = /\[img(?:=([^\]]+))?\]([^\[]*)\[\/img\]/i;

// The cover image URL of a calendar event (its desc is HTML-escaped BBCode), or ''.
function larpnetEventImageUrl(desc) {
	var m = LARPNET_ANY_IMAGE_RE.exec(htmlToText(desc || ""));
	if (!m) {
		return "";
	}
	var url = (m[1] || m[2] || "").trim();
	// [img=WxH]url[/img] is the size form, not a URL
	if (/^\d+x\d+$/.test(url)) {
		url = (m[2] || "").trim();
	}
	return /^https?:\/\//i.test(url) ? url : "";
}

function larpnetEscapeAttr(s) {
	return String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
}

// Wires up the "Add picture" control of the event form (calendar/event_form.tpl).
// Runs every time the form is loaded into the modal; works on the current DOM.
function larpnetEventImageInit() {
	var $desc = $("#comment-edit-text-desc");
	var $wrap = $("#larpnet-event-image");
	if (!$desc.length || !$wrap.length || $wrap.data("ready")) {
		return;
	}
	$wrap.data("ready", true);

	var $file = $("#larpnet-event-image-file");
	var $preview = $("#larpnet-event-image-preview");
	var $img = $("#larpnet-event-image-img");
	var $label = $("#larpnet-event-image-add-label");
	var $status = $("#larpnet-event-image-status");
	var $submit = $("#event-submit");

	function refresh() {
		var m = LARPNET_EVENT_IMAGE_RE.exec($desc.val());
		var url = m ? (m[2] && !/^\d+x\d+$/.test(m[2]) ? m[2] : m[3]).trim() : "";
		if (url) {
			$img.attr("src", url);
			$preview.prop("hidden", false);
			$label.text("Zmień zdjęcie");
		} else {
			$img.removeAttr("src");
			$preview.prop("hidden", true);
			$label.text("Dodaj zdjęcie");
		}
	}

	$("#larpnet-event-image-add").on("click", function () {
		$file.trigger("click");
	});

	$("#larpnet-event-image-remove").on("click", function () {
		$desc.val($desc.val().replace(LARPNET_EVENT_IMAGE_RE, "")).trigger("change");
		refresh();
	});

	$file.on("change", function () {
		var f = this.files && this.files[0];
		if (!f) {
			return;
		}
		var data = new FormData();
		data.append("userfile", f, f.name);
		$status.text("Wysyłanie…");
		$submit.prop("disabled", true);
		$.ajax({
			url: "media/photo/upload?album=" + encodeURIComponent("Wydarzenia"),
			type: "POST",
			data: data,
			processData: false,
			contentType: false,
		})
			.done(function (bbcode) {
				if (typeof bbcode !== "string" || bbcode.indexOf("[img") === -1) {
					$status.text("Nie udało się wysłać zdjęcia.");
					return;
				}
				// replace an existing cover, keep the rest of the description
				var rest = $desc.val().replace(LARPNET_EVENT_IMAGE_RE, "");
				$desc.val(bbcode.trim() + "\n" + rest).trigger("change");
				$status.text("");
				refresh();
			})
			.fail(function (xhr) {
				$status.text(xhr && xhr.responseText && xhr.responseText.length < 200 ? xhr.responseText : "Nie udało się wysłać zdjęcia.");
			})
			.always(function () {
				$submit.prop("disabled", false);
				$file.val("");
			});
	});

	$desc.on("input change", refresh);
	refresh();
}
// ------------------------------------------------------------------------

// loads the event into a modal
function showEvent(eventid) {
	addToModal(event_api + '/' + eventid);
}

function changeView(action, viewName) {
	$("#events-calendar").fullCalendar(action, viewName);
	var view = $("#events-calendar").fullCalendar("getView");
	$("#fc-title").text(view.title);
}

// The template for the bootstrap popover for displaying the event title and
// author (it's the nearly the same template we use in frio for the contact
// hover cards. So be careful when changing the css)
function eventHoverBodyTemplate() {
	var template =
		'\
		<div class="event-card-basic-content media">\
			<div class="event-card-details">\
				<div class="event-card-header">\
					<div class="event-card-left-date">\
						<span class="event-date-wrapper medium">\
							<span class="event-card-short-month">{5}</span>\
							<span class="event-card-short-date">{6}</span>\
						</span>\
					</div>\
					<div class="event-card-content media-body">\
						<div class="event-card-title">{2}</div>\
						<div class="event-property"><span class="event-card-date">{4}</span>{3}\
						{1}\
					</div>\
				</div>\
				<div class="clearfix"></div>\
			</div>\
		</div>';

	return template;
}

// The template for presenting the event location in the event hover-card
function eventHoverLocationTemplate() {
	var template =
		'<span aria-hidden="true"> · </span>\
			<span class="event-card-location"> {0}</span></div>';
	return template;
}

function eventHoverProfileNameTemplate() {
	var template =
		'\
			<div class="event-card-profile-name profile-entry-name">\
				<a href="{0}" class="userinfo">{1}</a>\
			</div>';
	return template;
}
// transform the event data to html so we can use it in the event hover-card
function eventHoverHtmlContent(event) {
	var eventLocation = "";
	var eventProfileName = "";
	// Get the Browser language
	var locale = window.navigator.userLanguage || window.navigator.language;
	var data = "";

	// Use the browser language for date formatting
	moment.locale(locale);

	// format dates to different styles
	var startDate = event.start.format('dd HH:mm');
	var monthShort = event.start.format('MMM');
	var dayNumberStart = event.start.format('DD');

	var formattedDate = startDate;

	// We only need the to format the end date if the event does have
	// a finish date.
	if (event.nofinish === 0 && event.end !== null) {
		var dayNumberEnd = event.end.format('DD');
		var endTime = event.end.format('HH:mm');

		formattedDate = startDate + " - " + endTime;

		// use a different Format (15. Feb - 18. Feb) if the events end date
		// is not the start date
		if (dayNumberStart !== dayNumberEnd) {
			formattedDate = event.start.format('Do MMM') + ' - ' + event.end.format('Do MMM');
		}
	}

	// Get the html template
	data = eventHoverBodyTemplate();

	// Get only template data if there exists location data
	if (event.location) {
		var eventLocationText = htmlToText(event.location);
		// Get the html template for formatting the location
		var eventLocationTemplate = eventHoverLocationTemplate();
		// Format the event location data according to the event location
		// template
		eventLocation = eventLocationTemplate.format(eventLocationText);
	}

	// Get only template data if there exists a profile name
	if (event.item["author-name"]) {
		// Get the template
		var eventProfileNameTemplate = eventHoverProfileNameTemplate();
		// Insert the data into the template
		eventProfileName = eventProfileNameTemplate.format(event.item["author-link"], event.item["author-name"]);
	}

	// Format the event data according to the event hover template
	var formatted = data.format(
		event.item["author-avatar"], // this isn't used at the present time
		eventProfileName,
		event.title,
		eventLocation,
		formattedDate,
		monthShort.replace(".", ""), // Get rid of possible dots in the string
		dayNumberStart,
	);

	// larpnet: the event picture as a cover above the card
	var cover = larpnetEventImageUrl(event.desc);
	if (cover) {
		formatted = "<div class='larpnet-event-cover'><img src='" + larpnetEscapeAttr(cover) + "' alt='' loading='lazy'></div>" + formatted;
	}

	return formatted;
}

// transform the list view event element into formatted html
function formatListViewEvent(event) {
	// The basic template for list view
	var template =
		'<td class="fc-list-item-title fc-widget-content">\
				<hr class="separator"></hr>\
				<div class="event-card">\
					<div class="popover-content hovercard-content">{0}</div>\
				</div>\
			</td>';
	// Use the formation of the event hover and insert it in the base list view template
	var formatted = template.format(eventHoverHtmlContent(event));

	return formatted;
}

// event_edit

// Load the html of the actual event and incect the output to the
// event-edit section.
function doEventPreview() {
	$("#event-edit-preview").val(1);
	$.post("calendar/api/create", $("#event-edit-form").serialize(), function (data) {
		$("#event-preview").append(data);
	});
	$("#event-edit-preview").val(0);
}

// The following functions show/hide the specific event-edit content
// in dependence of the selected nav.
function eventAclActive() {
	$("#event-edit-wrapper, #event-preview, #event-desc-wrapper").hide();
	$("#event-acl-wrapper").show();
}

function eventPreviewActive() {
	$("#event-acl-wrapper, #event-edit-wrapper, #event-desc-wrapper").hide();
	$("#event-preview").show();
	doEventPreview();
}

function eventEditActive() {
	$("#event-acl-wrapper, #event-preview, #event-desc-wrapper").hide();
	$("#event-edit-wrapper").show();

	// Make sure jot text does have really the active class (we do this because there are some
	// other events which trigger jot text.
	toggleEventNav($("#event-edit-lnk"));
}

function eventDescActive() {
	$("#event-edit-wrapper, #event-preview, #event-acl-wrapper").hide();
	$("#event-desc-wrapper").show();
}

// Give the active "event-nav" list element the class "active".
function toggleEventNav(elm) {
	// Select all li of #event-nav and remove the active class.
	$(elm).closest("#event-nav").children("li").removeClass("active");
	// Add the active class to the parent of the link which was selected.
	$(elm).parent("li").addClass("active");
}

// Disable the input for the finish date if it is not available.
function enableDisableFinishDate() {
	if ($("#id_nofinish").is(":checked")) $("#id_finish_text").prop("disabled", true);
	else $("#id_finish_text").prop("disabled", false);
}

// @license-end
