/*
 * DS AXIS Studio: make a video smaller in the browser (Studio.shrinkVideo, 2026-12-17).
 *
 * For a post a platform refused because its video is too big (the Sharer extension posts
 * up to 200 MB on a Facebook profile, Instagram takes up to 300 MB): the video is encoded
 * again as H.264 + AAC with Mediabunny (WebCodecs), at the bitrate that fits the size
 * limit with room to spare, and smaller (1080p, 720p, ...) when the bitrate is low.
 * Should the file still come out too big, it is made again at a lower bitrate.
 *
 * Studio.shrinkVideo(blob, { maxBytes, onProgress(fraction, label), signal }) -> Promise<Blob>
 */
(function () {
    'use strict';

    const Studio = window.Studio = window.Studio || {};
    const AUDIO_BPS = 128000;
    const MIN_VIDEO_BPS = 300000;

    // Short side of the picture for a video bitrate, and the most bits worth spending at it.
    const STEPS = [
        { min: 3500000, side: 1080, cap: 8000000 },
        { min: 1500000, side: 720, cap: 5000000 },
        { min: 800000, side: 540, cap: 3000000 },
        { min: 0, side: 480, cap: 2000000 },
    ];

    const even = (n) => Math.max(2, Math.round(n / 2) * 2);

    /** The size and bitrate to encode at so that `seconds` of video come to about `bytes`. */
    function plan(width, height, seconds, bytes, hasAudio) {
        const total = (bytes * 8) / seconds;
        const bps = Math.floor(total * 0.96 - (hasAudio ? AUDIO_BPS : 0)); // the MP4 box itself takes a little
        const step = STEPS.find((s) => bps >= s.min);
        const short = Math.min(width, height);
        const scale = short > step.side ? step.side / short : 1;

        return { width: even(width * scale), height: even(height * scale), bitrate: Math.min(bps, step.cap) };
    }

    Studio.shrinkVideo = async function (blob, opts) {
        opts = opts || {};
        const progress = opts.onProgress || (() => {});
        const signal = opts.signal || { aborted: false };
        const maxBytes = Number(opts.maxBytes) || 0;
        if (!(maxBytes > 0)) throw new Error('No size limit was given.');
        if (Studio.canExport && !Studio.canExport()) {
            throw new Error('This browser cannot make videos. Use Google Chrome or Microsoft Edge (version 110 or newer).');
        }

        const MB = await Studio.mediabunny();
        const input = new MB.Input({ source: new MB.BlobSource(blob), formats: MB.ALL_FORMATS });
        const video = await input.getPrimaryVideoTrack();
        if (!video) throw new Error('This file has no picture to make smaller.');
        const audio = await input.getPrimaryAudioTrack();
        const seconds = await input.computeDuration();
        if (!(seconds > 0.5)) throw new Error('Could not read how long this video is.');

        let fps = null;
        try {
            fps = (await video.computePacketStats(120)).averagePacketRate;
        } catch (e) {
            fps = null;
        }

        if (audio && !(await MB.canEncodeAudio('aac', { numberOfChannels: 2, sampleRate: 48000, bitrate: AUDIO_BPS }))) {
            progress(0, 'Loading the AAC audio encoder…');
            const aac = await import(Studio.aacEncoderUrl || '/studio-app/vendor/mediabunny-aac-encoder.min.js');
            aac.registerAacEncoder();
        }

        // Aim at 90% of the limit; a file that still comes out over it is made again, smaller.
        let aim = maxBytes * 0.9;
        for (let attempt = 1; attempt <= 3; attempt++) {
            const p = plan(video.displayWidth, video.displayHeight, seconds, aim, !!audio);
            if (p.bitrate < MIN_VIDEO_BPS) {
                throw new Error('This video is too long to fit in ' + Studio.bytes(maxBytes) + ' and still look good ('
                    + Math.round(seconds / 60) + ' minutes). Trim it in the editor, export it and post that.');
            }
            if (!(await MB.canEncodeVideo('avc', { width: p.width, height: p.height, bitrate: p.bitrate }))) {
                throw new Error('This browser cannot encode H.264 at ' + p.width + '×' + p.height + '. Update Chrome or Edge.');
            }
            const label = (attempt > 1 ? 'Still too big; again at a lower quality: ' : 'Making it smaller: ')
                + p.width + '×' + p.height + ', ' + (p.bitrate / 1e6).toFixed(1) + ' Mbps';
            progress(0, label);

            const output = new MB.Output({ format: new MB.Mp4OutputFormat({ fastStart: 'in-memory' }), target: new MB.BufferTarget() });
            const conversion = await MB.Conversion.init({
                input,
                output,
                video: {
                    codec: 'avc',
                    width: p.width,
                    height: p.height,
                    fit: 'fill',
                    bitrate: p.bitrate,
                    // 60 fps at a low bitrate looks worse than 30
                    frameRate: fps && fps > 31 && p.bitrate < 6000000 ? 30 : undefined,
                    forceTranscode: true,
                },
                audio: audio ? { codec: 'aac', bitrate: AUDIO_BPS, forceTranscode: true } : { discard: true },
            });
            if (!conversion.isValid) {
                const why = (conversion.discardedTracks || []).map((d) => d.reason).join(', ');
                throw new Error('This video could not be made smaller' + (why ? ' (' + why + ')' : '') + '.');
            }
            conversion.onProgress = (f) => {
                if (signal.aborted) conversion.cancel();
                progress(f, label);
            };
            try {
                await conversion.execute();
            } catch (e) {
                if (signal.aborted) throw new Error('Canceled.');
                throw e;
            }
            const size = output.target.buffer.byteLength;
            if (size <= maxBytes) {
                progress(1, 'Done: ' + Studio.bytes(size));
                return new Blob([output.target.buffer], { type: 'video/mp4' });
            }
            aim = aim * (maxBytes * 0.9 / size);
        }
        throw new Error('The video still came out over ' + Studio.bytes(maxBytes) + '. Trim it in the editor, export it and post that.');
    };
})();
