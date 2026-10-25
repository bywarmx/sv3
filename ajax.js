(function () {
    'use strict';

    // Referencias a elementos principales del dashboard.
    const messageBox = document.getElementById('ajax-message');
    const jobsBody = document.getElementById('jobs-body');
    const emptyJobs = document.getElementById('empty-jobs');
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const targetList = document.getElementById('target-list');
    const targetCount = document.getElementById('target-count');
    const checkedCount = document.getElementById('checked-count');
    const liveCount = document.getElementById('live-count');
    const deadCount = document.getElementById('dead-count');
    const unknownCount = document.getElementById('unknown-count');
    const percentCount = document.getElementById('percent-count');
    const speedCount = document.getElementById('speed-count');
    const progressWrap = document.getElementById('progress-wrap');
    const progressBar = document.getElementById('progress-bar');
    const liveCountPanel = document.getElementById('live-count-panel');
    const deadCountPanel = document.getElementById('dead-count-panel');
    const unknownCountPanel = document.getElementById('unknown-count-panel');
    const clearTargets = document.getElementById('clear-targets');
    const dlHere = document.getElementById('dlhere');
    const livePanel = document.getElementById('liv');
    const deadPanel = document.getElementById('dea');
    const unknownPanel = document.getElementById('unkk');
    const telegramBox = document.getElementById('telegram-box');
    const telegramToggles = document.querySelectorAll('#autopost, #autofile');
    const telegramClose = document.getElementById('telegram-close');
    const chatSelect = document.getElementById('idchat');
    const botInput = document.getElementById('bot');
    const telegramMessageInput = document.querySelector('input[name="telegram_message"]');
    const downloadButton = document.getElementById('download-button');
    const proxyList = document.getElementById('proxy-list');
    const antiDuplicate = document.getElementById('antiduplicate');
    const controlBatch = document.getElementById('controlck');
    const batchSizeLabel = document.getElementById('batch-size-label');
    const autoReset = document.getElementById('autoreset');
    const statusBox = document.getElementById('status');
    const sendLiveButton = document.getElementById('send-live');
    const downloadLiveButton = document.getElementById('download-live');
    const pluginSearchInput = document.getElementById('plugin-search');
    const sidebarPluginList = document.getElementById('sidebar-plugin-list');
    const pluginVisibleCount = document.getElementById('plugin-visible-count');
    const focusCheckerBtn = document.getElementById('focus-checker-btn');
    const importTargetsFile = document.getElementById('import-targets-file');
    const importProxiesFile = document.getElementById('import-proxies-file');
    const dedupeNowBtn = document.getElementById('dedupe-now-btn');
    const shuffleTargetsBtn = document.getElementById('shuffle-targets-btn');
    const resultFilterInput = document.getElementById('result-filter-input');

    let running = false;
    let batchSize = 1;
    let initialRunTotal = 0;
    let runStartTime = 0;
    let telegramBoxDismissed = false;
    let telegramChatConfigured = false;
    let speechUnlocked = false;
    let messageTimer = null;
    let sharedAudioCtx = null;

    // Mantiene fijo exclusivamente el tema Classic Legacy.
    document.documentElement.setAttribute('data-theme', 'legacy');
    try {
        localStorage.removeItem('byw_sv4_theme');
    } catch (e) {}

    if (focusCheckerBtn && targetList) {
        focusCheckerBtn.addEventListener('click', function () {
            targetList.focus();
            targetList.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    // Si no hay CSRF, la pagina actual no usa el flujo AJAX.
    if (!csrfMeta) {
        return;
    }

    // Escapa HTML antes de insertar resultados recibidos del backend.
    function escapeHtml(value) {
        return String(value || '').replace(/[&<>"']/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    // Muestra mensajes temporales arriba del panel.
    function setMessage(message, isError) {
        if (!messageBox) {
            return;
        }
        if (messageTimer) {
            clearTimeout(messageTimer);
            messageTimer = null;
        }
        messageBox.textContent = message || '';
        messageBox.hidden = !message;
        messageBox.classList.toggle('alert', Boolean(isError));
        messageBox.classList.toggle('notice', !isError);
        if (message) {
            messageTimer = setTimeout(function () {
                messageBox.hidden = true;
            }, 4000);
        }
    }

    // Lee el token CSRF activo.
    function csrfToken() {
        return csrfMeta.getAttribute('content') || '';
    }

    // Sincroniza CSRF cuando el backend devuelve uno nuevo.
    function updateCsrf(token) {
        if (!token) {
            return;
        }
        csrfMeta.setAttribute('content', token);
        document.querySelectorAll('input[name="csrf_token"]').forEach(function (input) {
            input.value = token;
        });
    }

    // Construye URLs API respetando instalaciones en subcarpeta.
    function actionUrl(action) {
        const base = document.body ? (document.body.getAttribute('data-app-base') || '') : '';
        return (base || '') + '/?route=api&action=' + encodeURIComponent(action);
    }

    let sessionExpiredHandled = false;

    function isSessionExpiredResponse(response, data) {
        return response.status === 401
            || response.status === 419
            || response.headers.get('X-Session-Expired') === '1'
            || Boolean(data && data.session_expired);
    }

    function handleSessionExpired() {
        if (sessionExpiredHandled) {
            return;
        }
        sessionExpiredHandled = true;
        running = false;
        alert('La cookie murio. Se recargara el sitio.');
        window.location.reload();
    }

    function setCounter(element, value) {
        if (element) {
            element.textContent = String(value);
        }
    }

    function updateProgressAndSpeed() {
        const checked = parseInt(checkedCount ? checkedCount.textContent : '0', 10) || 0;
        const total = initialRunTotal > 0 ? initialRunTotal : (parseInt(targetCount ? targetCount.textContent : '0', 10) || 0);
        const pct = total > 0 ? Math.min(100, Math.round((checked / total) * 100)) : 0;

        if (percentCount) {
            percentCount.textContent = pct + '%';
        }
        if (progressBar) {
            progressBar.style.width = pct + '%';
        }
        if (progressWrap) {
            progressWrap.hidden = total === 0 && !running;
        }

        if (speedCount) {
            if (runStartTime > 0 && checked > 0) {
                const elapsedMinutes = Math.max(0.01, (Date.now() - runStartTime) / 60000);
                const cpm = Math.round(checked / elapsedMinutes);
                speedCount.textContent = cpm + '/m';
            } else {
                speedCount.textContent = '0/m';
            }
        }
    }

    // Sonidos pequenos reutilizando una sola instancia de AudioContext para cero overhead.
    function playTone(frequency, duration, type) {
        const AudioContext = window.AudioContext || window.webkitAudioContext;
        if (!AudioContext) {
            return;
        }
        try {
            if (!sharedAudioCtx || sharedAudioCtx.state === 'closed') {
                sharedAudioCtx = new AudioContext();
            }
            if (sharedAudioCtx.state === 'suspended') {
                sharedAudioCtx.resume();
            }
            const oscillator = sharedAudioCtx.createOscillator();
            const gain = sharedAudioCtx.createGain();
            oscillator.type = type || 'sine';
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0.001, sharedAudioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.22, sharedAudioCtx.currentTime + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.001, sharedAudioCtx.currentTime + duration);
            oscillator.connect(gain);
            gain.connect(sharedAudioCtx.destination);
            oscillator.start();
            oscillator.stop(sharedAudioCtx.currentTime + duration);
        } catch (e) {}
    }

    function playLiveSound() {
        playTone(880, 0.12, 'sine');
    }

    function playUnknownSound() {
        playTone(180, 0.22, 'sawtooth');
    }

    function unlockSpeech() {
        if (speechUnlocked || !('speechSynthesis' in window)) {
            return;
        }
        speechUnlocked = true;
        const utterance = new SpeechSynthesisUtterance(' ');
        utterance.lang = 'en-US';
        utterance.volume = 0.01;
        window.speechSynthesis.speak(utterance);
    }

    if ('speechSynthesis' in window && window.speechSynthesis.onvoiceschanged !== undefined) {
        window.speechSynthesis.onvoiceschanged = function () {
            window.speechSynthesis.getVoices();
        };
    }

    // Notificacion por voz cuando termina el proceso.
    function speakFinished() {
        const base = document.body ? (document.body.getAttribute('data-app-base') || '') : '';
        const audio = new Audio((base || '') + '/audio/end.mp3');
        audio.volume = 1;
        audio.play().catch(function () {
            playTone(660, 0.35, 'square');
        });
    }

    function setStatus(message, className) {
        if (!statusBox) {
            return;
        }
        statusBox.textContent = message;
        statusBox.className = 'checker-status ' + (className || 'status-waiting');
    }

    // Recalcula contadores de Live, Dead, Unknow y Checked.
    function syncResultCounters() {
        const jobs = jobsBody ? Array.from(jobsBody.querySelectorAll('tr')) : [];
        let live = 0;
        let dead = 0;
        let unknown = 0;
        let checked = 0;

        jobs.forEach(function (row) {
            const statusNode = row.querySelector('.status');
            const value = statusNode ? statusNode.textContent.toLowerCase() : '';
            if (value && value !== 'pending') {
                checked++;
            }
            if (value.includes('live') || value.includes('success') || value.includes('ready')) {
                live++;
            } else if (value.includes('dead') || value.includes('error') || value.includes('disabled')) {
                dead++;
            } else if (value && value !== 'pending') {
                unknown++;
            }
        });

        setCounter(liveCount, live);
        setCounter(deadCount, dead);
        setCounter(unknownCount, unknown);
        setCounter(checkedCount, checked);
        setCounter(liveCountPanel, live);
        setCounter(deadCountPanel, dead);
        setCounter(unknownCountPanel, unknown);
    }

    function showResultPanel(panelId) {
        if (livePanel) {
            livePanel.hidden = panelId !== 'liv';
        }
        if (deadPanel) {
            deadPanel.hidden = panelId !== 'dea';
        }
        if (unknownPanel) {
            unknownPanel.hidden = panelId !== 'unkk';
        }
    }

    // Alterna paneles de resultados sin perder contenido.
    function toggleResultPanel(panelId) {
        const panels = {
            liv: livePanel,
            dea: deadPanel,
            unkk: unknownPanel
        };
        const panel = panels[panelId];
        if (panel) {
            const shouldShow = panel.hidden;
            Object.keys(panels).forEach(function (key) {
                if (panels[key] && key !== panelId) {
                    panels[key].hidden = true;
                }
            });
            panel.hidden = !shouldShow;
        }
    }

    function startResultUi() {
        if (dlHere) {
            dlHere.hidden = false;
        }
        showResultPanel('liv');
    }

    // Limpia resultados y contadores antes de una corrida nueva.
    function resetResultUi() {
        if (dlHere) {
            dlHere.hidden = true;
        }
        showResultPanel('');
        ['lives', 'deads', 'unknow'].forEach(function (id) {
            const node = document.getElementById(id);
            if (node) {
                node.innerHTML = '';
            }
        });
        [liveCount, deadCount, unknownCount, checkedCount, liveCountPanel, deadCountPanel, unknownCountPanel].forEach(function (node) {
            setCounter(node, 0);
        });
        initialRunTotal = 0;
        runStartTime = 0;
        updateProgressAndSpeed();
    }

    // Convierte un textarea en lista de lineas limpias.
    function linesFromTextarea(textarea) {
        if (!textarea) {
            return [];
        }
        return textarea.value.split(/\r\n|\r|\n/).map(function (line) {
            return line.trim();
        }).filter(Boolean);
    }

    function setLines(textarea, lines) {
        if (textarea) {
            textarea.value = lines.join('\n');
        }
    }

    // Elimina entradas duplicadas cuando esta activo Anti duplicate.
    function removeDuplicateTargets(force) {
        if (!targetList) {
            return 0;
        }
        let lines = linesFromTextarea(targetList);
        const before = lines.length;
        if (force || (antiDuplicate && antiDuplicate.checked)) {
            lines = Array.from(new Set(lines));
        }
        setLines(targetList, lines);
        updateTargetCount();
        return before - lines.length;
    }

    // Normaliza lista de proxies quitando vacios.
    function cleanProxies() {
        if (!proxyList) {
            return;
        }
        let proxies = Array.from(new Set(linesFromTextarea(proxyList)));
        if (proxies.length === 0) {
            proxyList.value = '';
            return;
        }
        setLines(proxyList, proxies);
    }

    // Rota proxies para repartirlos entre lineas.
    function getNextProxy() {
        if (!proxyList) {
            return '';
        }
        const proxies = linesFromTextarea(proxyList);
        if (proxies.length === 0) {
            return '';
        }
        const current = proxies.shift();
        proxies.push(current);
        setLines(proxyList, proxies);
        return current;
    }

    function setDownloadState(isRunning) {
        running = isRunning;
        if (!downloadButton) {
            return;
        }
        downloadButton.textContent = isRunning ? 'Stop' : 'Download';
        downloadButton.value = isRunning ? 'Stop' : 'Download';
    }

    // Prepara targets, proxies, batch y estado visual antes de iniciar.
    function prepareDownloadRun() {
        if (!targetList) {
            return false;
        }

        if (autoReset && autoReset.checked) {
            resetResultUi();
        }

        removeDuplicateTargets(false);
        cleanProxies();

        const currentLines = linesFromTextarea(targetList);
        if (currentLines.length === 0) {
            setDownloadState(false);
            targetList.disabled = false;
            if (antiDuplicate) {
                antiDuplicate.disabled = false;
            }
            setStatus('Invalid List!', 'status-error');
            return false;
        }

        initialRunTotal = currentLines.length;
        runStartTime = Date.now();
        setCounter(targetCount, initialRunTotal);
        updateProgressAndSpeed();

        targetList.disabled = true;
        if (antiDuplicate) {
            antiDuplicate.disabled = true;
        }
        startResultUi();
        setStatus('Checker Running', 'status-running');
        targetList.scrollTop = 0;
        return true;
    }

    // Incrementa un contador visual.
    function incrementCounter(element) {
        const current = parseInt(element ? element.textContent : '0', 10) || 0;
        setCounter(element, current + 1);
    }

    // Convierte HTML legacy en texto plano para copias y Telegram.
    function stripHtml(value) {
        const tmp = document.createElement('div');
        tmp.innerHTML = value || '';
        return tmp.innerText || tmp.textContent || '';
    }

    // Obtiene el chat configurado para autopost/autofile.
    function chatId() {
        if (botInput && botInput.value) {
            return botInput.value;
        }
        return chatSelect ? chatSelect.value : '';
    }

    // Envia texto a Telegram de forma segura a traves del backend (sin exponer bot token en el navegador).
    async function sendTelegramText(text) {
        const id = chatId();
        if (!id || !text.trim()) {
            return false;
        }
        const formData = new FormData();
        formData.set('csrf_token', csrfToken());
        formData.set('tgid', id);
        formData.set('text', text);

        const response = await fetch(actionUrl('telegram-send'), {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        });
        const data = await response.json();
        setMessage(data.ok ? 'Sent to Telegram.' : (data.message || 'Telegram rejected the message.'), !data.ok);
        return Boolean(data.ok);
    }

    // Envia archivo TXT a Telegram a traves del backend.
    async function sendTelegramDocument(name, text) {
        const id = chatId();
        if (!id || !text.trim()) {
            return false;
        }
        const formData = new FormData();
        formData.set('csrf_token', csrfToken());
        formData.set('tgid', id);
        formData.append('document', new Blob([text], { type: 'text/plain' }), (name || 'lives') + '.txt');

        const response = await fetch(actionUrl('telegram-send'), {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        });
        const data = await response.json();
        setMessage(data.ok ? 'File sent to Telegram.' : (data.message || 'Telegram rejected the file.'), !data.ok);
        return Boolean(data.ok);
    }

    // Lee el texto acumulado del panel Live.
    function liveText() {
        const lives = document.getElementById('lives');
        return lives ? (lives.innerText || '') : '';
    }

    // Descarga localmente un TXT generado en el navegador.
    function downloadTextFile(name, text) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
        link.download = (name || 'lives') + '.txt';
        link.click();
        URL.revokeObjectURL(link.href);
    }

    // Detecta respuestas HTML completas para aislarlas en iframe.
    function looksLikeFullDocument(html) {
        return /<(html|head|body|style|script)\b/i.test(html || '');
    }

    function unknownMessageHtml(line, message) {
        return escapeHtml(line) + '<span class="report"> ==► ' + escapeHtml(message) + '</span><br>';
    }

    function deadMessageHtml(line, message) {
        const parts = String(line || '').split('|');
        const label = (parts.length > 1 ? parts.slice(1).join('|') : line || 'Unknown').trim();
        return '<span class="list">Dead ❌ ' + escapeHtml(label) + ' </span><span class="report"> ==► ' + escapeHtml(message) + '</span><br>';
    }

    function unknownFallbackMessage(line, html, pluginNotFound, type) {
        if (pluginNotFound) {
            return 'Plugin not found';
        }
        if (!String(html || '').trim() && type === 'unknown') {
            return 'No response';
        }
        return '';
    }

    function appendUnknownMessage(target, line, message) {
        const wrapper = document.createElement('div');
        wrapper.className = 'unknown-line result-entry';
        wrapper.appendChild(document.createTextNode(line || 'Unknown'));

        const report = document.createElement('span');
        report.className = 'report';
        report.textContent = ' ==► ' + (message || 'No response');
        wrapper.appendChild(report);

        target.appendChild(wrapper);
    }

    // Agrega una respuesta al panel correspondiente y actualiza contadores.
    function appendResult(type, html, line, fallbackMessage) {
        const targetId = type === 'live' ? 'lives' : (type === 'dead' ? 'deads' : 'unknow');
        const target = document.getElementById(targetId);
        if (target) {
            if (type === 'unknown' && fallbackMessage) {
                appendUnknownMessage(target, line, fallbackMessage);
            } else if (type === 'unknown' && looksLikeFullDocument(html)) {
                const wrapper = document.createElement('div');
                wrapper.className = 'unknown-frame-wrap result-entry';

                const title = document.createElement('div');
                title.className = 'unknown-frame-title';
                title.textContent = line || 'Respuesta HTML';

                const frame = document.createElement('iframe');
                frame.className = 'unknown-frame';
                frame.setAttribute('sandbox', '');
                frame.srcdoc = html || '';

                wrapper.appendChild(title);
                wrapper.appendChild(frame);
                target.appendChild(wrapper);
            } else {
                const entry = document.createElement('div');
                entry.className = 'result-entry';
                entry.innerHTML = html || '';
                target.appendChild(entry);
            }
        }

        if (type === 'live') {
            incrementCounter(liveCount);
            incrementCounter(liveCountPanel);
        } else if (type === 'dead') {
            incrementCounter(deadCount);
            incrementCounter(deadCountPanel);
        } else {
            incrementCounter(unknownCount);
            incrementCounter(unknownCountPanel);
            showResultPanel('unkk');
        }
        incrementCounter(checkedCount);
        updateProgressAndSpeed();
        applyResultFilter();
    }

    // Ejecuta una sola linea contra el backend con reintentos con backoff ante caidas de red.
    async function runLine(line, proxy) {
        const formData = new FormData();
        formData.set('csrf_token', csrfToken());
        formData.set('urllist', line);
        if (proxy) {
            formData.set('proxy', proxy);
        }

        let attempt = 0;
        while (running) {
            try {
                const response = await fetch(actionUrl('run-line') + '&rand=' + encodeURIComponent(String(Math.random())), {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'Accept': 'text/html',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                });

                if (isSessionExpiredResponse(response)) {
                    handleSessionExpired();
                    throw new Error('SESSION_EXPIRED');
                }

                const text = await response.text();
                if (text.trim() === 'SESSION_EXPIRED') {
                    handleSessionExpired();
                    throw new Error('SESSION_EXPIRED');
                }

                return text;
            } catch (err) {
                if (err && err.message === 'SESSION_EXPIRED') {
                    throw err;
                }
                if (!running) {
                    throw err;
                }
                attempt++;
                const delayMs = Math.min(2000, 150 * attempt);
                await new Promise(function (resolve) {
                    setTimeout(resolve, delayMs);
                });
            }
        }
        return '';
    }

    // Procesa una linea: proxy, respuesta, clasificacion y autopost.
    async function processLine(line) {
        if (targetList) {
            targetList.setAttribute('data-last-line', line);
        }
        const proxy = getNextProxy();
        const html = await runLine(line, proxy);
        const fullDocument = looksLikeFullDocument(html);
        const pluginNotFound = !fullDocument && html.includes('Plugin not found');
        const emptyResponse = !fullDocument && !String(html || '').trim();
        const noPluginResponse = !fullDocument && html.includes('No plugin response');
        const type = html.includes('Live  ✅') || html.includes('Live ✅') ? 'live' : (html.includes('Dead ❌') || emptyResponse || noPluginResponse ? 'dead' : 'unknown');
        const fallbackMessage = unknownFallbackMessage(line, html, pluginNotFound, type);
        const resultHtml = html || (type === 'dead' ? deadMessageHtml(line, fallbackMessage || 'No response') : unknownMessageHtml(line, fallbackMessage || 'No response'));
        appendResult(type, resultHtml, line, fallbackMessage);
        if (type === 'live') {
            playLiveSound();
            const autoPost = document.getElementById('autopost');
            if (autoPost && autoPost.checked) {
                const prefix = line.split('|')[0] || '';
                sendTelegramText('[' + prefix + '] ' + stripHtml(html)).catch(function () {});
            }
        }
        return type;
    }

    // Bucle principal por batches hasta terminar o detenerse.
    async function runCheckerLoop() {
        while (running) {
            const lines = linesFromTextarea(targetList);
            if (lines.length === 0) {
                finishDownloadRun();
                if (targetList) {
                    targetList.value = '';
                }
                return;
            }

            const currentBatch = lines.slice(0, batchSize);
            const results = await Promise.all(currentBatch.map(processLine));
            lines.splice(0, currentBatch.length);
            setLines(targetList, lines);

            if (results.includes('unknown')) {
                playUnknownSound();
                setDownloadState(false);
                if (targetList) {
                    targetList.disabled = false;
                }
                if (antiDuplicate) {
                    antiDuplicate.disabled = false;
                }
                setStatus('Checker Stopped', 'status-error');
                return;
            }
        }
    }

    // Restaura UI y dispara autofile cuando termina la corrida.
    function finishDownloadRun() {
        setDownloadState(false);
        if (targetList) {
            targetList.disabled = false;
        }
        if (antiDuplicate) {
            antiDuplicate.disabled = false;
        }
        const autoFile = document.getElementById('autofile');
        if (autoFile && autoFile.checked) {
            const firstLine = targetList ? (targetList.getAttribute('data-last-line') || 'lives') : 'lives';
            const name = (firstLine.split('|')[0] || 'lives') + '_' + new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
            sendTelegramDocument(name, liveText()).catch(function () {});
        }
        setStatus('Checker Success!', 'status-success');
        speakFinished();
    }

    // Renderiza la tabla de jobs normales cuando se usa el API de jobs.
    function renderJobs(jobs) {
        if (!jobsBody) {
            syncResultCounters();
            return;
        }
        jobsBody.innerHTML = '';
        if (!jobs || jobs.length === 0) {
            if (emptyJobs) {
                emptyJobs.hidden = false;
            }
            syncResultCounters();
            return;
        }

        if (emptyJobs) {
            emptyJobs.hidden = true;
        }

        jobs.forEach(function (job) {
            const id = escapeHtml(job.id);
            const row = document.createElement('tr');
            row.setAttribute('data-job-id', job.id || '');
            row.innerHTML = `
                <td>${escapeHtml(job.label)}</td>
                <td>${escapeHtml(job.plugin_id)}</td>
                <td class="target">${escapeHtml(job.target)}</td>
                <td><span class="status">${escapeHtml(job.status || 'pending')}</span></td>
                <td class="target">${escapeHtml(job.message || '')}</td>
                <td>${escapeHtml(job.created_at || '')}</td>
                <td>
                    <form method="post" action="${document.body.getAttribute('data-app-base') || ''}/?route=run-job" data-ajax-action="run-job">
                        <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken())}">
                        <input type="hidden" name="id" value="${id}">
                        <button type="submit">Ejecutar</button>
                    </form>
                    <form method="post" action="${document.body.getAttribute('data-app-base') || ''}/?route=delete-job" data-ajax-action="delete-job">
                        <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken())}">
                        <input type="hidden" name="id" value="${id}">
                        <button class="ghost" type="submit">Eliminar</button>
                    </form>
                </td>
            `;
            jobsBody.appendChild(row);
        });
        syncResultCounters();
    }

    // Actualiza contador de lineas pendientes cuando se edita el textarea manualmente.
    function updateTargetCount() {
        if (!targetList || !targetCount) {
            return;
        }
        const count = linesFromTextarea(targetList).length;
        if (!running) {
            targetCount.textContent = String(count);
            initialRunTotal = count;
        }
    }

    // Maneja formularios marcados con data-ajax-action.
    async function submitAjax(form) {
        const action = form.getAttribute('data-ajax-action');
        if (!action) {
            return;
        }

        if (action === 'create-jobs-bulk') {
            if (running) {
                setDownloadState(false);
                if (targetList) {
                    targetList.disabled = false;
                }
                if (antiDuplicate) {
                    antiDuplicate.disabled = false;
                }
                setStatus('Checker Stopped', 'status-error');
                return;
            }

            setDownloadState(true);
            if (!prepareDownloadRun()) {
                return;
            }
            runCheckerLoop().catch(function () {
                setMessage('No se pudo completar la accion AJAX.', true);
                setDownloadState(false);
                if (targetList) {
                    targetList.disabled = false;
                }
                if (antiDuplicate) {
                    antiDuplicate.disabled = false;
                }
                setStatus('Checker Error', 'status-error');
            });
            return;
        }

        const button = form.querySelector('button[type="submit"]');
        const formData = new FormData(form);
        formData.set('csrf_token', csrfToken());
        if (targetList) {
            formData.set('targets', targetList.value);
        }
        if (proxyList) {
            formData.set('proxies', proxyList.value);
        }

        if (button) {
            button.disabled = true;
        }

        try {
            const response = await fetch(actionUrl(action), {
                method: 'POST',
                body: formData,
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            const data = await response.json();
            if (isSessionExpiredResponse(response, data)) {
                handleSessionExpired();
                return;
            }
            updateCsrf(data.csrf_token);
            setMessage(data.message || '', !data.ok);

            if (Array.isArray(data.jobs)) {
                renderJobs(data.jobs);
            }

            if (data.ok && action === 'create-job') {
                form.reset();
            }
            if (action === 'create-jobs-bulk' && running) {
                finishDownloadRun();
            }
        } catch (error) {
            if (error && error.message === 'SESSION_EXPIRED') {
                return;
            }
            setMessage('No se pudo completar la accion AJAX.', true);
            if (action === 'create-jobs-bulk') {
                setDownloadState(false);
                if (targetList) {
                    targetList.disabled = false;
                }
                if (antiDuplicate) {
                    antiDuplicate.disabled = false;
                }
                setStatus('Checker Error', 'status-error');
            }
        } finally {
            if (button) {
                button.disabled = false;
            }
        }
    }

    // Intercepta formularios AJAX para evitar recargar la pagina.
    document.addEventListener('submit', function (event) {
        const form = event.target.closest('form[data-ajax-action]');
        if (!form) {
            return;
        }
        unlockSpeech();
        event.preventDefault();
        submitAjax(form);
    });

    document.addEventListener('click', unlockSpeech, { once: true });

    // Mantiene actualizado el contador al escribir en el textarea.
    if (targetList) {
        targetList.addEventListener('input', updateTargetCount);
        updateTargetCount();
    }

    // Boton para limpiar entradas y resultados.
    if (clearTargets && targetList) {
        clearTargets.addEventListener('click', function () {
            targetList.value = '';
            resetResultUi();
            updateTargetCount();
            setDownloadState(false);
            targetList.disabled = false;
            if (antiDuplicate) {
                antiDuplicate.disabled = false;
            }
            setStatus('Checker Waiting!', 'status-waiting');
            targetList.focus();
        });
    }

    // Control del tamano de batch para ejecutar varias lineas a la vez.
    if (controlBatch) {
        controlBatch.addEventListener('change', function () {
            if (controlBatch.checked) {
                const value = window.prompt('Enter number of tickets per batch (1 - 25)', String(batchSize || 5));
                if (value === null) {
                    controlBatch.checked = false;
                    batchSize = 1;
                    if (batchSizeLabel) {
                        batchSizeLabel.textContent = '1';
                    }
                    return;
                }
                batchSize = parseInt(value, 10) || 1;
                if (batchSize < 1) {
                    batchSize = 1;
                } else if (batchSize > 25) {
                    batchSize = 25;
                }
                if (batchSizeLabel) {
                    batchSizeLabel.textContent = String(batchSize);
                }
                setMessage('Batch size set to ' + batchSize + '.', false);
            } else {
                batchSize = 1;
                if (batchSizeLabel) {
                    batchSizeLabel.textContent = '1';
                }
            }
        });
    }

    // Buscador de plugins en la barra lateral y click para insertar formato.
    if (pluginSearchInput && sidebarPluginList) {
        pluginSearchInput.addEventListener('input', function () {
            const q = pluginSearchInput.value.trim().toLowerCase();
            let visible = 0;
            sidebarPluginList.querySelectorAll('li').forEach(function (item) {
                const name = item.getAttribute('data-plugin-name') || '';
                const match = !q || name.includes(q);
                item.hidden = !match;
                if (match) {
                    visible++;
                }
            });
            if (pluginVisibleCount) {
                pluginVisibleCount.textContent = String(visible);
            }
        });

        sidebarPluginList.addEventListener('click', function (event) {
            const li = event.target.closest('li[data-plugin-example]');
            if (!li || !targetList || targetList.disabled) {
                return;
            }
            const example = li.getAttribute('data-plugin-example') || '';
            const prefix = example.includes('|') ? (example.split('|')[0] + '|') : '';
            if (prefix) {
                const current = targetList.value.trim();
                targetList.value = current ? (current + '\n' + prefix) : prefix;
                targetList.focus();
                updateTargetCount();
                setMessage('Inserted prefix: ' + prefix, false);
            }
        });
    }

    // Herramientas rapidas: cargar archivos .txt, limpiar duplicados, mezclar.
    function bindFileLoader(inputEl, textareaEl, labelName) {
        if (!inputEl || !textareaEl) {
            return;
        }
        inputEl.addEventListener('change', function () {
            const file = inputEl.files && inputEl.files[0];
            if (!file) {
                return;
            }
            const reader = new FileReader();
            reader.onload = function (e) {
                const content = String(e.target.result || '').trim();
                if (content) {
                    const existing = textareaEl.value.trim();
                    textareaEl.value = existing ? (existing + '\n' + content) : content;
                    updateTargetCount();
                    setMessage('Loaded ' + labelName + ' from ' + file.name, false);
                }
                inputEl.value = '';
            };
            reader.readAsText(file);
        });
    }

    bindFileLoader(importTargetsFile, targetList, 'targets');
    bindFileLoader(importProxiesFile, proxyList, 'proxies');

    // Soporte Drag & Drop sobre target-list y proxy-list.
    [targetList, proxyList].forEach(function (area) {
        if (!area) {
            return;
        }
        area.addEventListener('dragover', function (e) {
            e.preventDefault();
            area.classList.add('drag-over');
        });
        area.addEventListener('dragleave', function () {
            area.classList.remove('drag-over');
        });
        area.addEventListener('drop', function (e) {
            e.preventDefault();
            area.classList.remove('drag-over');
            if (area.disabled) {
                return;
            }
            const file = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
            if (!file) {
                return;
            }
            const reader = new FileReader();
            reader.onload = function (ev) {
                const content = String(ev.target.result || '').trim();
                if (content) {
                    const existing = area.value.trim();
                    area.value = existing ? (existing + '\n' + content) : content;
                    updateTargetCount();
                    setMessage('Dropped file loaded: ' + file.name, false);
                }
            };
            reader.readAsText(file);
        });
    });

    if (dedupeNowBtn) {
        dedupeNowBtn.addEventListener('click', function () {
            if (running) {
                return;
            }
            const removed = removeDuplicateTargets(true);
            cleanProxies();
            setMessage('Cleaned list (' + removed + ' duplicate(s) removed).', false);
        });
    }

    if (shuffleTargetsBtn && targetList) {
        shuffleTargetsBtn.addEventListener('click', function () {
            if (running) {
                return;
            }
            const lines = linesFromTextarea(targetList);
            for (let i = lines.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1));
                const temp = lines[i];
                lines[i] = lines[j];
                lines[j] = temp;
            }
            setLines(targetList, lines);
            setMessage('Targets shuffled (' + lines.length + ' lines).', false);
        });
    }

    // Filtro en tiempo real sobre los paneles de resultados.
    function applyResultFilter() {
        if (!resultFilterInput) {
            return;
        }
        const q = resultFilterInput.value.trim().toLowerCase();
        document.querySelectorAll('.result-body .result-entry').forEach(function (entry) {
            if (!q) {
                entry.hidden = false;
                return;
            }
            const text = (entry.innerText || entry.textContent || '').toLowerCase();
            entry.hidden = !text.includes(q);
        });
    }

    if (resultFilterInput) {
        resultFilterInput.addEventListener('input', applyResultFilter);
    }

    // Muestra el popup de chat solo cuando hace falta configurarlo.
    function syncTelegramBox() {
        if (!telegramBox) {
            return;
        }
        const enabled = Array.from(telegramToggles).some(function (input) {
            return input.checked;
        });
        if (!enabled) {
            telegramBoxDismissed = false;
            telegramChatConfigured = false;
        }
        telegramBox.hidden = !enabled || telegramBoxDismissed || telegramChatConfigured;
    }

    function hasTelegramChatValue() {
        return Boolean((botInput && botInput.value.trim()) || (chatSelect && chatSelect.value));
    }

    telegramToggles.forEach(function (input) {
        input.addEventListener('change', function () {
            const anotherTelegramOptionEnabled = Array.from(telegramToggles).some(function (toggle) {
                return toggle !== input && toggle.checked;
            });
            if (input.checked) {
                if (anotherTelegramOptionEnabled) {
                    telegramChatConfigured = hasTelegramChatValue();
                }
                telegramBoxDismissed = anotherTelegramOptionEnabled || telegramChatConfigured;
            }
            syncTelegramBox();
        });
    });
    syncTelegramBox();

    if (telegramClose) {
        telegramClose.addEventListener('click', function () {
            telegramChatConfigured = hasTelegramChatValue();
            telegramBoxDismissed = true;
            syncTelegramBox();
        });
    }

    if (chatSelect && botInput) {
        botInput.value = chatSelect.value;
        chatSelect.addEventListener('change', function () {
            botInput.value = chatSelect.value;
            telegramChatConfigured = Boolean(chatSelect.value);
            telegramBoxDismissed = telegramChatConfigured;
            syncTelegramBox();
        });
        botInput.addEventListener('input', function () {
            telegramChatConfigured = Boolean(botInput.value.trim());
            telegramBoxDismissed = telegramChatConfigured;
            syncTelegramBox();
        });
    }

    // Envio manual a Telegram con Enter en el input de mensaje.
    if (telegramMessageInput) {
        telegramMessageInput.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter') {
                return;
            }

            event.preventDefault();
            const text = telegramMessageInput.value.trim();
            if (!text) {
                return;
            }

            sendTelegramText(text)
                .then(function (ok) {
                    if (ok) {
                        telegramMessageInput.value = '';
                    }
                })
                .catch(function () {
                    setMessage('No se pudo enviar a Telegram.', true);
                });
        });
    }

    // Envia el bloque Live a Telegram.
    if (sendLiveButton) {
        sendLiveButton.addEventListener('click', function () {
            sendTelegramDocument('lives', liveText()).catch(function () {
                setMessage('No se pudo enviar a Telegram.', true);
            });
        });
    }

    // Descarga manual del bloque Live.
    if (downloadLiveButton) {
        downloadLiveButton.addEventListener('click', function () {
            const name = window.prompt('Nombre del archivo:', 'lives');
            if (name) {
                downloadTextFile(name, liveText());
            }
        });
    }

    // Delegacion de clicks para List file, tabs de resultados, descargas, limpieza y copiado.
    document.addEventListener('click', function (event) {
        const filelistControl = event.target.closest('[data-filelist-select]');
        if (filelistControl) {
            event.preventDefault();
            const mode = filelistControl.getAttribute('data-filelist-select');
            document.querySelectorAll('input[name="entries[]"]').forEach(function (checkbox) {
                if (mode === 'all') {
                    checkbox.checked = true;
                } else if (mode === 'none') {
                    checkbox.checked = false;
                } else if (mode === 'invert') {
                    checkbox.checked = !checkbox.checked;
                }
            });
            return;
        }

        const tab = event.target.closest('[data-result-panel]');
        if (tab) {
            event.preventDefault();
            toggleResultPanel(tab.getAttribute('data-result-panel') || 'liv');
            return;
        }

        const downloadBtn = event.target.closest('[data-download-target]');
        if (downloadBtn) {
            const targetId = downloadBtn.getAttribute('data-download-target');
            const defaultName = downloadBtn.getAttribute('data-download-name') || 'results';
            const targetEl = document.getElementById(targetId);
            if (targetEl) {
                const name = window.prompt('Nombre del archivo:', defaultName);
                if (name) {
                    downloadTextFile(name, targetEl.innerText || '');
                }
            }
            return;
        }

        const clearBtn = event.target.closest('[data-clear-target]');
        if (clearBtn) {
            const targetId = clearBtn.getAttribute('data-clear-target');
            const targetEl = document.getElementById(targetId);
            if (targetEl) {
                targetEl.innerHTML = '';
                if (targetId === 'lives') {
                    setCounter(liveCount, 0);
                    setCounter(liveCountPanel, 0);
                } else if (targetId === 'deads') {
                    setCounter(deadCount, 0);
                    setCounter(deadCountPanel, 0);
                } else if (targetId === 'unknow') {
                    setCounter(unknownCount, 0);
                    setCounter(unknownCountPanel, 0);
                }
                setMessage('Cleared panel.', false);
            }
            return;
        }

        const button = event.target.closest('[data-copy-target]');
        if (!button) {
            return;
        }
        const target = document.getElementById(button.getAttribute('data-copy-target'));
        if (!target) {
            return;
        }
        const textToCopy = target.innerText || '';

        function fallbackCopy(text) {
            try {
                const textArea = document.createElement('textarea');
                textArea.value = text;
                textArea.style.top = '0';
                textArea.style.left = '0';
                textArea.style.position = 'fixed';
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                const successful = document.execCommand('copy');
                document.body.removeChild(textArea);
                if (successful) {
                    setMessage('Result copied to clipboard.', false);
                } else {
                    setMessage('Failed to copy.', true);
                }
            } catch (err) {
                setMessage('Failed to copy: ' + err, true);
            }
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(textToCopy)
                .then(function () {
                    setMessage('Result copied to clipboard.', false);
                })
                .catch(function () {
                    fallbackCopy(textToCopy);
                });
        } else {
            fallbackCopy(textToCopy);
        }
    });

    syncResultCounters();
})();
