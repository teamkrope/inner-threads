const formats = [
    'audio/mp4;codecs=mp4a.40.2',
    'audio/webm;codecs=opus',
    'audio/ogg;codecs=opus',
    'audio/mp4',
    'audio/webm',
    'audio/ogg',
];
const extensions = { 'audio/mp4': 'm4a', 'audio/webm': 'webm', 'audio/ogg': 'ogg' };

export function canRecordVoice() {
    return Boolean(globalThis.navigator?.mediaDevices?.getUserMedia && typeof globalThis.MediaRecorder === 'function');
}

export function voiceTime(seconds) {
    const elapsed = Number.isFinite(seconds) ? Math.max(0, Math.floor(seconds)) : 0;
    return Math.floor(elapsed / 60) + ':' + String(elapsed % 60).padStart(2, '0');
}

export function summarizeWaveform(samples, limit = 32) {
    const count = Math.min(samples.length, limit);
    return Array.from({ length: count }, (_, index) => {
        const start = Math.floor(index * samples.length / count);
        const end = Math.floor((index + 1) * samples.length / count);
        return Math.max(...samples.slice(start, end));
    });
}

function microphoneMeter() {
    let context;
    try {
        const AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext;
        if (!AudioContext) return null;
        context = new AudioContext();
        void context.resume().catch(() => {});
        const analyser = context.createAnalyser();
        analyser.fftSize = 512;
        const frames = new Float32Array(analyser.fftSize);
        return {
            connect(stream) {
                context.createMediaStreamSource(stream).connect(analyser);
            },
            level() {
                if (context.state !== 'running') return 0;
                analyser.getFloatTimeDomainData(frames);
                let energy = 0;
                for (const frame of frames) energy += frame * frame;
                const rms = Math.sqrt(energy / frames.length);
                return Math.round(Math.min(100, Math.sqrt(Math.max(0, rms - .002)) * 250));
            },
            close() {
                if (context.state !== 'closed') void context.close().catch(() => {});
            },
        };
    } catch {
        if (context && context.state !== 'closed') void context.close().catch(() => {});
        return null;
    }
}

export async function captureVoice({ signal, maxSeconds, maxBytes, onTime, onLevel }) {
    let meter = microphoneMeter();
    const closeMeter = () => {
        meter?.close();
        meter = null;
        signal.removeEventListener('abort', closeMeter);
    };
    signal.addEventListener('abort', closeMeter, { once: true });
    let stream;
    try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (error) {
        closeMeter();
        throw error;
    }
    const release = () => stream.getTracks().forEach(track => track.stop());
    if (signal.aborted) {
        closeMeter();
        release();
        return null;
    }
    try {
        meter?.connect(stream);
    } catch {
        closeMeter();
    }

    let recorder;
    try {
        const mimeType = formats.find(type => MediaRecorder.isTypeSupported?.(type));
        recorder = new MediaRecorder(stream, mimeType ? { mimeType } : undefined);
        recorder.start(250);
    } catch (error) {
        closeMeter();
        release();
        throw error;
    }

    const maxDuration = maxSeconds * 1000;
    let resumedAt = performance.now();
    let elapsed = 0;
    let timer;
    const chunks = [];
    const peaks = [];
    let mimeType = recorder.mimeType;
    let bytes = 0;
    let tooLarge = false;
    const recordElapsed = () => {
        if (resumedAt === null) return;
        elapsed = Math.min(maxDuration, elapsed + performance.now() - resumedAt);
        resumedAt = null;
    };
    const stop = () => {
        clearInterval(timer);
        recordElapsed();
        if (recorder.state !== 'inactive') recorder.stop();
        closeMeter();
        release();
    };
    const startClock = () => {
        timer = setInterval(() => {
            if (resumedAt === null) return;
            const duration = Math.min(maxDuration, elapsed + performance.now() - resumedAt);
            onTime(duration / 1000);
            if (meter) {
                const peak = meter.level();
                peaks.push(peak);
                onLevel(peak);
            }
            if (duration >= maxDuration) stop();
        }, 80);
    };
    const togglePause = () => {
        if (recorder.state === 'recording') {
            recorder.pause();
            recordElapsed();
            clearInterval(timer);
            stream.getAudioTracks().forEach(track => { track.enabled = false; });
            onTime(elapsed / 1000);
        } else if (recorder.state === 'paused') {
            stream.getAudioTracks().forEach(track => { track.enabled = true; });
            recorder.resume();
            resumedAt = performance.now();
            startClock();
        }
        return recorder.state;
    };
    const cleanup = () => {
        clearInterval(timer);
        recordElapsed();
        signal.removeEventListener('abort', stop);
        closeMeter();
        release();
    };
    const result = new Promise((resolve, reject) => {
        recorder.addEventListener('dataavailable', ({ data }) => {
            if (signal.aborted || tooLarge || !data.size) return;
            bytes += data.size;
            if (bytes > maxBytes) {
                tooLarge = true;
                chunks.length = 0;
                stop();
                return;
            }
            mimeType = data.type || mimeType;
            chunks.push(data);
        });
        recorder.addEventListener('error', ({ error }) => {
            stop();
            cleanup();
            reject(error ?? new Error('Recording failed.'));
        }, { once: true });
        recorder.addEventListener('stop', () => {
            cleanup();
            if (signal.aborted) {
                resolve(null);
                return;
            }
            if (tooLarge) {
                reject(new RangeError('The recording exceeds the upload limit.'));
                return;
            }
            const type = (mimeType || recorder.mimeType).split(';')[0].toLowerCase().replace(/^video\//, 'audio/');
            if (!chunks.length || !extensions[type]) {
                reject(new DOMException('No supported audio was recorded.', 'NotSupportedError'));
                return;
            }
            resolve({
                file: new File(chunks, 'voice-message.' + extensions[type], { type }),
                durationMs: Math.max(1, Math.round(elapsed)),
                waveform: summarizeWaveform(peaks),
            });
        }, { once: true });
    });
    signal.addEventListener('abort', stop, { once: true });
    startClock();

    return { stop, togglePause, result };
}
