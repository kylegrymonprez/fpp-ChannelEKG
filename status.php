<style>
#ekgLiveGrid {
	display: flex;
	flex-wrap: wrap;
	gap: 12px;
	margin-top: 12px;
}
.ekgCard {
	position: relative;
	border: 1px solid var(--bs-border-color, #ccc);
	border-radius: 6px;
	padding: 8px 10px;
	width: 220px;
}
.ekgCard .ekgRemoveBtn {
	position: absolute;
	top: 2px;
	right: 4px;
	border: none;
	background: transparent;
	color: var(--bs-danger, #c0392b);
	font-size: 1.2em;
	line-height: 1;
	padding: 2px 6px;
	cursor: pointer;
}
.ekgCard .ekgRemoveBtn:hover {
	color: var(--bs-danger-text-emphasis, #e74c3c);
}
.ekgCard .ekgLabel {
	font-weight: bold;
	font-size: 0.95em;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}
.ekgCard .ekgChannelNum {
	font-size: 0.8em;
	opacity: 0.7;
}
.ekgIndicator {
	display: inline-block;
	width: 9px;
	height: 9px;
	border-radius: 50%;
	border: 2px solid var(--bs-secondary, #888);
	background: transparent;
	margin-right: 5px;
	vertical-align: middle;
}
.ekgIndicator.ekgActive {
	border-color: var(--bs-success, #2ecc71);
	background: var(--bs-success, #2ecc71);
}
.ekgCard .ekgValue {
	font-size: 1.8em;
	font-weight: bold;
	margin: 2px 0 4px 0;
}
.ekgCard svg {
	width: 100%;
	height: 70px;
	display: block;
}
.ekgCard .ekgLine {
	fill: none;
	stroke: var(--bs-primary, #2e86de);
	stroke-width: 1.5px;
}
.ekgCard .ekgAxis {
	stroke: var(--bs-border-color, #ccc);
	stroke-width: 1px;
}
#ekgTabsNav {
	margin-top: 12px;
	margin-bottom: 0;
}
</style>

<div id="global" class="settings">
<div class="container-fluid settingsTable settingsGroupTable">

	<div class="row"><div class="col-md">
		Pick up to 128 raw output channels to monitor. Choose a configured model to add its
		channels directly, or enter raw channel numbers manually - a single channel, a range
		(e.g. 1-16), or a comma-separated list (e.g. 1-16, 20, 32-40). Changes apply immediately.
	</div></div>

	<div class="row align-items-center" style="margin-top:8px;">
		<div class="col-auto">Model:</div>
		<div class="col-auto">
			<select id="ekgModelSelect" class="form-select form-select-sm" onchange="ekgModelChanged()" style="width:220px;">
				<option value="">-- Manual channel entry --</option>
			</select>
		</div>
		<div class="col-auto" id="ekgModelInfo" style="display:none;"></div>
		<div class="col-auto" id="ekgModelAddRow" style="display:none;">
			<button class="btn btn-primary btn-sm" onclick="ekgAddModelChannels()">Add all <span id="ekgModelAddCount"></span> channels</button>
		</div>
		<div class="col-auto">
			<button class="btn btn-outline-danger btn-sm" onclick="ekgRemoveAllChannels()">Remove All</button>
		</div>
	</div>

	<div class="row align-items-center" style="margin-top:8px;">
		<div class="col-auto">Or add specific channels:</div>
		<div class="col-auto">
			Channels <input type="text" id="ekgManualChannel" class="form-control form-control-sm d-inline-block" placeholder="e.g. 1-16, 20, 32-40" title="A channel number, a range (start-end), or a comma-separated list of either" style="width:180px;" onkeydown="if (event.key === 'Enter') ekgAddManualChannel();">
		</div>
		<div class="col-auto">
			Label <input type="text" id="ekgLabel" class="form-control form-control-sm d-inline-block" placeholder="optional label" style="width:180px;">
		</div>
		<div class="col-auto">
			<button class="btn btn-outline-primary btn-sm" onclick="ekgAddManualChannel()">Add</button>
		</div>
	</div>

	<div class="row"><div class="col-auto">
		<span id="ekgSaveStatus"></span>
	</div></div>

</div>

<hr>

<ul class="nav nav-pills pageContent-tabs" id="ekgTabsNav" role="tablist" style="display:none;"></ul>
<div id="ekgLiveGrid"></div>

</div>

<script>
var ekgModels = [];
var ekgSelectedModel = null;
var ekgPicked = [];      // [{channel:int, label:string}]
var ekgHistory = {};     // channel -> [[t,v], ...]
var ekgLastSince = 0;
var ekgPollTimer = null;
var EKG_HISTORY_MS = 30000;
var EKG_MAX_CHANNELS = 128;
// Matches DMX_CHANNELS_PER_TAB in FPP's own testing.php (Display Testing >
// Channel Fader), so the two pages group channels the same way.
var EKG_CHANNELS_PER_TAB = 16;
var ekgActiveTab = 0;
// "Active" means a controller is actually sending data to the channel right
// now - a locally playing sequence/playlist, or bridged E1.31/Artnet/DDP
// input from another controller - not just "the value happens to be
// changing" (a bridged fixture can be held on a steady value and still be
// getting fresh packets every frame). There's no per-channel plugin API for
// this in FPP today, so it's approximated from two real signals:
//   - api/fppd/e131stats: per-input packet counters with a startChannel
//     range. A rising packetsReceived count means that range is actively
//     receiving right now; this IS real per-channel (per-range) truth.
//   - api/system/status: status_name != "idle" means a sequence/playlist is
//     playing. This is global, not scoped to which channels that sequence
//     covers (FPP doesn't expose that to plugins), so it marks every
//     monitored channel active rather than just the ones truly in range.
var ekgUniverseStats = {};      // key -> {start, end, packetsReceived, lastActiveAt}
var ekgSequencePlaying = false;
var EKG_ACTIVITY_POLL_MS = 1000;
var EKG_ACTIVITY_GRACE_MS = 2500;

function ekgLoadModels() {
	$.getJSON('api/models', function (data) {
		ekgModels = data || [];
		var sel = document.getElementById('ekgModelSelect');
		for (var i = 0; i < ekgModels.length; i++) {
			var m = ekgModels[i];
			if (!m || !m.Name) continue;
			var opt = document.createElement('option');
			opt.value = m.Name;
			opt.text = m.Name;
			sel.appendChild(opt);
		}
	});
}

function ekgFindModel(name) {
	for (var i = 0; i < ekgModels.length; i++) {
		if (ekgModels[i].Name === name) return ekgModels[i];
	}
	return null;
}

function ekgModelChanged() {
	var name = document.getElementById('ekgModelSelect').value;
	var infoEl = document.getElementById('ekgModelInfo');
	var addRow = document.getElementById('ekgModelAddRow');
	if (!name) {
		ekgSelectedModel = null;
		infoEl.style.display = 'none';
		addRow.style.display = 'none';
		return;
	}
	var m = ekgFindModel(name);
	if (!m) return;
	ekgSelectedModel = m;

	var startChannel = parseInt(m.StartChannel, 10) || 1;
	var channelCount = parseInt(m.ChannelCount, 10) || 0;
	var endChannel = startChannel + channelCount - 1;
	infoEl.textContent = channelCount + ' raw channels (Ch ' + startChannel + '-' + endChannel + ')';
	infoEl.style.display = '';

	var addCount = channelCount;
	document.getElementById('ekgModelAddCount').textContent = addCount;
	addRow.style.display = '';
}

// Bulk-adds every RAW output channel of the selected model (up to the
// EKG_MAX_CHANNELS overall cap) - sequential from StartChannel, no
// pixel/color grouping. A model with more channels than fit on one tab just
// spills onto however many tabs it needs (see EKG_CHANNELS_PER_TAB).
function ekgAddModelChannels() {
	if (!ekgSelectedModel) return;
	var startChannel = parseInt(ekgSelectedModel.StartChannel, 10) || 1;
	var channelCount = parseInt(ekgSelectedModel.ChannelCount, 10) || 0;
	var toAdd = channelCount;
	var added = 0;
	var firstAdded = null;
	for (var i = 0; i < toAdd; i++) {
		if (ekgPicked.length >= EKG_MAX_CHANNELS) break;
		var channel = startChannel + i;
		var exists = false;
		for (var j = 0; j < ekgPicked.length; j++) {
			if (ekgPicked[j].channel === channel) { exists = true; break; }
		}
		if (exists) continue;
		ekgPicked.push({ channel: channel, label: ekgSelectedModel.Name + ' Ch' + (i + 1) });
		if (firstAdded === null || channel < firstAdded) firstAdded = channel;
		added++;
	}
	// Jump to the tab holding what was just added, so it's visible right away
	// instead of silently landing on a tab the user isn't looking at.
	ekgSortPicked();
	if (added > 0) ekgFocusChannel(firstAdded);
	ekgSave();
	if (added < toAdd) {
		alert('Added ' + added + ' of ' + toAdd + ' channels - the ' + EKG_MAX_CHANNELS +
			' channel monitoring limit was reached or some were already in the list.');
	}
}

// Keeps the monitored list in ascending channel order, so newly added
// channels slot in among existing ones instead of being appended at the end.
function ekgSortPicked() {
	ekgPicked.sort(function (a, b) { return a.channel - b.channel; });
}

// After a sort, switch to the tab holding the given channel so whatever was
// just added is visible right away.
function ekgFocusChannel(channel) {
	for (var i = 0; i < ekgPicked.length; i++) {
		if (ekgPicked[i].channel === channel) {
			ekgActiveTab = Math.floor(i / EKG_CHANNELS_PER_TAB);
			return;
		}
	}
}

function ekgRemoveAllChannels() {
	ekgPicked = [];
	ekgActiveTab = 0;
	ekgSave();
}

// Parses the manual channel box: a single channel ("5"), a range ("1-16"),
// or a comma/space-separated list of either ("1-16, 20, 32-40"). Returns the
// expanded channels in entry order with duplicates dropped, or a string error
// message. Expansion stops once it exceeds EKG_MAX_CHANNELS, so a typo like
// "1-1000000" can't build a giant array - nothing past the cap could be
// monitored anyway.
function ekgParseChannelList(text) {
	var tokens = String(text).split(/[\s,;]+/).filter(function (t) { return t !== ''; });
	if (!tokens.length) return 'Enter a channel number, a range (e.g. 1-16), or a comma-separated list.';
	var channels = [];
	var seen = {};
	for (var i = 0; i < tokens.length; i++) {
		var m = /^(\d+)(?:-(\d+))?$/.exec(tokens[i]);
		if (!m) return '"' + tokens[i] + '" is not a valid channel or range (use e.g. 5 or 1-16).';
		var a = parseInt(m[1], 10);
		var b = m[2] !== undefined ? parseInt(m[2], 10) : a;
		if (a < 1 || b < 1) return 'Channel numbers start at 1.';
		if (b < a) return 'Range "' + tokens[i] + '" ends before it starts.';
		for (var ch = a; ch <= b && channels.length <= EKG_MAX_CHANNELS; ch++) {
			if (seen[ch]) continue;
			seen[ch] = true;
			channels.push(ch);
		}
	}
	return channels;
}

function ekgAddManualChannel() {
	var parsed = ekgParseChannelList(document.getElementById('ekgManualChannel').value);
	if (typeof parsed === 'string') {
		alert(parsed);
		return;
	}
	if (ekgPicked.length >= EKG_MAX_CHANNELS) {
		alert('Only ' + EKG_MAX_CHANNELS + ' channels can be monitored at once.');
		return;
	}
	var labelBase = document.getElementById('ekgLabel').value;
	var single = parsed.length === 1;
	var added = 0, skippedExisting = 0, firstAdded = null;
	for (var i = 0; i < parsed.length; i++) {
		var channel = parsed[i];
		var exists = false;
		for (var j = 0; j < ekgPicked.length; j++) {
			if (ekgPicked[j].channel === channel) { exists = true; break; }
		}
		if (exists) { skippedExisting++; continue; }
		if (ekgPicked.length >= EKG_MAX_CHANNELS) break;
		// A label applies as-is to a single channel; for several it becomes a
		// prefix numbered like model channels ("Label Ch1", "Label Ch2", ...).
		var label = labelBase
			? (single ? labelBase : labelBase + ' Ch' + (i + 1))
			: ('Channel ' + channel);
		ekgPicked.push({ channel: channel, label: label });
		if (firstAdded === null || channel < firstAdded) firstAdded = channel;
		added++;
	}
	if (single && skippedExisting) {
		alert('Channel ' + parsed[0] + ' is already in the list.');
		return;
	}
	if (added > 0) {
		ekgSortPicked();
		ekgFocusChannel(firstAdded);
		document.getElementById('ekgManualChannel').value = '';
		document.getElementById('ekgLabel').value = '';
		ekgSave();
	}
	if (added < parsed.length) {
		var ofTotal = parsed.length > EKG_MAX_CHANNELS ? '' : ' of ' + parsed.length;
		alert('Added ' + added + ofTotal + ' channels - the ' + EKG_MAX_CHANNELS +
			' channel monitoring limit was reached or some were already in the list.');
	}
}

// Removes a channel by its channel number (unique) from the live grid/staged list.
function ekgRemoveChannel(channel) {
	ekgPicked = ekgPicked.filter(function (c) { return c.channel !== channel; });
	ekgSave();
}

function ekgSave() {
	ekgSortPicked();
	$.ajax({
		url: 'api/plugin-apis/ChannelEKG/config',
		method: 'POST',
		contentType: 'application/json',
		data: JSON.stringify(ekgPicked),
		success: function (data) {
			ekgPicked = data || [];
			ekgSortPicked();
			// The backend replaces its whole channel list on save, so every
			// channel's sample buffer - even an unchanged one - restarts empty.
			ekgHistory = {};
			ekgLastSince = 0;
			ekgRenderLiveGrid();
			var status = document.getElementById('ekgSaveStatus');
			status.textContent = 'Saved.';
			setTimeout(function () { status.textContent = ''; }, 2000);
		},
		error: function (xhr) {
			alert('Save failed: ' + xhr.responseText);
		}
	});
}

function ekgLoadCurrentConfig() {
	$.getJSON('api/plugin-apis/ChannelEKG/config', function (data) {
		ekgPicked = data || [];
		ekgSortPicked();
		ekgRenderLiveGrid();
		ekgStartPolling();
	});
}

// Splits ekgPicked into pages of EKG_CHANNELS_PER_TAB, the same grouping
// FPP's own Display Testing > Channel Fader tab uses for its DMX sliders.
function ekgTabCount() {
	return Math.max(1, Math.ceil(ekgPicked.length / EKG_CHANNELS_PER_TAB));
}

// Rebuilds the tab nav from ekgPicked/ekgActiveTab. Hidden entirely when
// everything fits on one tab, since there's nothing to switch between.
function ekgRenderTabsNav() {
	var nav = document.getElementById('ekgTabsNav');
	var numTabs = ekgTabCount();
	if (ekgPicked.length <= EKG_CHANNELS_PER_TAB) {
		nav.style.display = 'none';
		nav.innerHTML = '';
		return;
	}
	if (ekgActiveTab >= numTabs) ekgActiveTab = numTabs - 1;
	if (ekgActiveTab < 0) ekgActiveTab = 0;

	var html = '';
	for (var t = 0; t < numTabs; t++) {
		var active = (t === ekgActiveTab) ? ' active' : '';
		html += '<li class="nav-item"><a href="#" class="nav-link' + active + '" role="tab" ' +
			'aria-selected="' + (t === ekgActiveTab ? 'true' : 'false') + '" ' +
			'onclick="ekgSelectTab(' + t + '); return false;">Page ' + (t + 1) + '</a></li>';
	}
	nav.innerHTML = html;
	nav.style.display = '';
}

// Switches the active tab. Rebuilding through ekgRenderLiveGrid() tears down
// the previous tab's cards/charts and builds the new tab's from scratch,
// rather than pre-building every tab and toggling visibility.
function ekgSelectTab(t) {
	ekgActiveTab = t;
	ekgRenderLiveGrid();
}

// Rebuilds the tab nav and the live grid for the active tab only, from
// ekgPicked. History is kept for every channel still in ekgPicked - including
// ones on other tabs, so switching back to a tab resumes its graphs rather
// than restarting them - and dropped only for channels no longer in the list
// at all.
function ekgRenderLiveGrid() {
	var grid = document.getElementById('ekgLiveGrid');
	var stillPicked = {};
	for (var i = 0; i < ekgPicked.length; i++) {
		stillPicked[ekgPicked[i].channel] = true;
	}
	for (var ch in ekgHistory) {
		if (!stillPicked[ch]) delete ekgHistory[ch];
	}

	ekgRenderTabsNav();

	var first = ekgActiveTab * EKG_CHANNELS_PER_TAB;
	var last = Math.min(first + EKG_CHANNELS_PER_TAB, ekgPicked.length);

	grid.innerHTML = '';
	for (var i = first; i < last; i++) {
		var c = ekgPicked[i];
		if (!ekgHistory[c.channel]) ekgHistory[c.channel] = [];
		var safeLabel = $('<div>').text(c.label).html();
		var card = document.createElement('div');
		card.className = 'ekgCard';
		card.id = 'ekgCard_' + c.channel;
		card.innerHTML =
			'<button type="button" class="ekgRemoveBtn" onclick="ekgRemoveChannel(' + c.channel + ')" title="Remove">&times;</button>' +
			'<div class="ekgLabel" title="' + safeLabel + '">' + safeLabel + '</div>' +
			'<div class="ekgChannelNum"><span class="ekgIndicator" id="ekgInd_' + c.channel + '" title="No live data"></span>Channel ' + c.channel + '</div>' +
			'<div class="ekgValue" id="ekgVal_' + c.channel + '">-</div>' +
			'<svg id="ekgSvg_' + c.channel + '" viewBox="0 0 200 70" preserveAspectRatio="none"></svg>';
		grid.appendChild(card);
	}
}

function ekgStartPolling() {
	if (ekgPollTimer) return;
	ekgPoll();
	ekgPollActivitySignals();
}

function ekgParseChannelRange(str) {
	var parts = String(str).split('-');
	var start = parseInt(parts[0], 10);
	var end = parts.length > 1 ? parseInt(parts[1], 10) : start;
	return { start: start, end: end };
}

function ekgIsChannelBridged(channel) {
	var now = Date.now();
	for (var key in ekgUniverseStats) {
		var u = ekgUniverseStats[key];
		if (channel >= u.start && channel <= u.end && (now - u.lastActiveAt) <= EKG_ACTIVITY_GRACE_MS) {
			return true;
		}
	}
	return false;
}

// Polled separately from channel data, and less often - these are coarser
// signals (per-input-range packet counters, and a global playback flag) that
// don't need 250ms granularity.
function ekgPollActivitySignals() {
	$.getJSON('api/fppd/e131stats', function (data) {
		var universes = (data && data.universes) || [];
		var now = Date.now();
		var seen = {};
		for (var i = 0; i < universes.length; i++) {
			var u = universes[i];
			var range = ekgParseChannelRange(u.startChannel);
			var key = u.id + '|' + u.startChannel;
			seen[key] = true;
			var packets = parseInt(u.packetsReceived, 10) || 0;
			var prev = ekgUniverseStats[key];
			var lastActiveAt = (prev && prev.lastActiveAt) || 0;
			if (!prev || packets > prev.packetsReceived) {
				lastActiveAt = now;
			}
			ekgUniverseStats[key] = { start: range.start, end: range.end, packetsReceived: packets, lastActiveAt: lastActiveAt };
		}
		for (var key2 in ekgUniverseStats) {
			if (!seen[key2]) delete ekgUniverseStats[key2];
		}
	});
	$.getJSON('api/system/status', function (status) {
		ekgSequencePlaying = !!(status && status.status_name && status.status_name !== 'idle');
	});
	setTimeout(ekgPollActivitySignals, EKG_ACTIVITY_POLL_MS);
}

function ekgPoll() {
	if (ekgPicked.length === 0) {
		ekgPollTimer = setTimeout(ekgPoll, 250);
		return;
	}
	$.getJSON('api/plugin-apis/ChannelEKG/data?since=' + ekgLastSince, function (data) {
		if (!data) return;
		var now = data.now;
		ekgLastSince = now;
		var cutoff = now - EKG_HISTORY_MS;
		var channels = data.channels || [];
		for (var i = 0; i < channels.length; i++) {
			var cd = channels[i];
			var hist = ekgHistory[cd.channel] || [];
			for (var j = 0; j < cd.samples.length; j++) {
				hist.push(cd.samples[j]);
			}
			while (hist.length && hist[0][0] < cutoff) {
				hist.shift();
			}
			ekgHistory[cd.channel] = hist;

			var valEl = document.getElementById('ekgVal_' + cd.channel);
			if (valEl) valEl.textContent = cd.value;

			var indEl = document.getElementById('ekgInd_' + cd.channel);
			if (indEl) {
				var active = ekgSequencePlaying || ekgIsChannelBridged(cd.channel);
				indEl.classList.toggle('ekgActive', active);
				indEl.title = active ?
					'A sequence, playlist, or bridged input is actively sending data to this channel' :
					'Nothing is currently sending data to this channel';
			}

			ekgDrawChart(cd.channel, hist, now);
		}
	}).always(function () {
		ekgPollTimer = setTimeout(ekgPoll, 250);
	});
}

var SVG_NS = 'http://www.w3.org/2000/svg';

// Maps v from [d0,d1] to [r0,r1] - the one piece of d3-scaleLinear this chart
// needs. Not pulling in d3 itself: FPP core doesn't bundle it (js/d3.v7.min.js
// 404s on a stock install), so relying on it silently broke every chart here.
function ekgLinearScale(domain, range) {
	var d0 = domain[0], d1 = domain[1], r0 = range[0], r1 = range[1];
	return function (v) {
		if (d1 === d0) return r0;
		return r0 + (v - d0) / (d1 - d0) * (r1 - r0);
	};
}

function ekgLinePath(xScale, yScale, hist) {
	var d = '';
	for (var i = 0; i < hist.length; i++) {
		d += (i === 0 ? 'M' : 'L') + xScale(hist[i][0]).toFixed(2) + ',' + yScale(hist[i][1]).toFixed(2) + ' ';
	}
	return d;
}

function ekgDrawChart(channel, hist, now) {
	var svg = document.getElementById('ekgSvg_' + channel);
	if (!svg) return;
	var x = ekgLinearScale([now - EKG_HISTORY_MS, now], [0, 200]);
	var y = ekgLinearScale([0, 255], [65, 2]);

	// The y-domain is fixed (0-255), so the three reference lines never move -
	// built once per card and reused rather than redrawn every poll.
	if (!svg.querySelector('.ekgAxisGroup')) {
		var axisGroup = document.createElementNS(SVG_NS, 'g');
		axisGroup.setAttribute('class', 'ekgAxisGroup');
		[0, 128, 255].forEach(function (v) {
			var line = document.createElementNS(SVG_NS, 'line');
			line.setAttribute('class', 'ekgAxis');
			line.setAttribute('x1', 0);
			line.setAttribute('x2', 200);
			line.setAttribute('y1', y(v));
			line.setAttribute('y2', y(v));
			axisGroup.appendChild(line);
		});
		svg.appendChild(axisGroup);
	}

	var path = svg.querySelector('path.ekgLine');
	if (!path) {
		path = document.createElementNS(SVG_NS, 'path');
		path.setAttribute('class', 'ekgLine');
		svg.appendChild(path);
	}
	path.setAttribute('d', ekgLinePath(x, y, hist));
}

$(document).ready(function () {
	ekgLoadModels();
	ekgLoadCurrentConfig();
});
</script>
