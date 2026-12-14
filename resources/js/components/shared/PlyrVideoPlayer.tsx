import React, { useEffect, useRef, useState, useCallback } from 'react';
import { createPortal } from 'react-dom';
import Plyr from 'plyr';
import 'plyr/dist/plyr.css';
import { AlertCircle, Check, Sparkles, Play, Pause, RotateCcw, RotateCw } from 'lucide-react';
import { useSettings } from '../../context/SettingsContext';
import { useAuth } from '../../context/AuthContext';
import { PlyrSettings } from '../../types';

interface PlyrVideoPlayerProps {
    url?: string | null;
    title?: string;
    autoplay?: boolean;
    poster?: string;
    className?: string;
    onEnded?: () => void;
    // Optional watermark override for live admin preview or testing
    previewWatermark?: {
        enabled: boolean;
        fields?: ('name' | 'email' | 'phone' | 'reg_no')[];
        opacity?: number;
        speed?: 'slow' | 'normal' | 'fast';
        fontSize?: 'xs' | 'small' | 'medium';
        color?: string;
        style?: 'badge' | 'text';
        sampleUser?: {
            name?: string;
            email?: string;
            phone?: string;
            registration_number?: string;
        };
    };
}

/**
 * Extracts YouTube video ID from various YouTube URL formats including shorts, watch, embed, youtu.be.
 */
export const extractYouTubeId = (url?: string | null): string | null => {
    if (!url) return null;
    const cleanUrl = url.trim();
    const regExp = /(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?|shorts)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/i;
    const match = cleanUrl.match(regExp);
    return match ? match[1] : null;
};

/**
 * Extracts Vimeo video ID from Vimeo URL formats.
 */
export const extractVimeoId = (url?: string | null): string | null => {
    if (!url) return null;
    const cleanUrl = url.trim();
    const regExp = /vimeo\.com\/(?:channels\/(?:\w+\/)?|groups\/([^\/]*)\/videos\/|album\/(\d+)\/video\/|)(\d+)(?:$|\/|\?)/;
    const match = cleanUrl.match(regExp);
    return match ? match[3] : null;
};

const QUALITY_STORAGE_KEY = 'novonex_video_quality';
const SPEED_STORAGE_KEY = 'novonex_video_speed';
const SPEED_OPTIONS = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

const REWIND_10_SVG = `
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" class="plyr__custom-seek-icon" width="20" height="20" fill="none" stroke="currentColor">
    <path d="M 12 4.5 A 7.5 7.5 0 1 0 18.2 8.2" stroke-width="1.8" stroke-linecap="round" fill="none" />
    <polygon points="12.5,1.5 7.5,4.5 12.5,7.5" fill="currentColor" stroke="none" />
    <text x="12" y="14.6" text-anchor="middle" font-size="7.5" font-family="system-ui, -apple-system, sans-serif" font-weight="800" fill="currentColor" stroke="none" letter-spacing="-0.5px">10</text>
</svg>
<span class="plyr__sr-only">Rewind 10s</span>
`.trim();

const FORWARD_10_SVG = `
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" class="plyr__custom-seek-icon" width="20" height="20" fill="none" stroke="currentColor">
    <path d="M 12 4.5 A 7.5 7.5 0 1 1 5.8 8.2" stroke-width="1.8" stroke-linecap="round" fill="none" />
    <polygon points="11.5,1.5 16.5,4.5 11.5,7.5" fill="currentColor" stroke="none" />
    <text x="12" y="14.6" text-anchor="middle" font-size="7.5" font-family="system-ui, -apple-system, sans-serif" font-weight="800" fill="currentColor" stroke="none" letter-spacing="-0.5px">10</text>
</svg>
<span class="plyr__sr-only">Forward 10s</span>
`.trim();

const applyCustomSeekIcons = (container?: HTMLElement | null) => {
    if (!container) return;

    const rewindBtn = container.querySelector('button[data-plyr="rewind"]');
    if (rewindBtn && !rewindBtn.querySelector('.plyr__custom-seek-icon')) {
        rewindBtn.innerHTML = REWIND_10_SVG;
        rewindBtn.setAttribute('title', 'Rewind 10s');
        rewindBtn.setAttribute('aria-label', 'Rewind 10s');
    }

    const forwardBtn = container.querySelector('button[data-plyr="fast-forward"]');
    if (forwardBtn && !forwardBtn.querySelector('.plyr__custom-seek-icon')) {
        forwardBtn.innerHTML = FORWARD_10_SVG;
        forwardBtn.setAttribute('title', 'Forward 10s');
        forwardBtn.setAttribute('aria-label', 'Forward 10s');
    }
};

const QUALITY_OPTIONS = [
    { label: '1080p', detail: 'Full HD', value: '1080p', ytLevel: 'hd1080' },
    { label: '720p', detail: 'HD', value: '720p', ytLevel: 'hd720' },
    { label: '480p', detail: 'Standard', value: '480p', ytLevel: 'large' },
    { label: '360p', detail: 'Data Saver', value: '360p', ytLevel: 'medium' },
    { label: 'Auto', detail: 'Automatic', value: 'auto', ytLevel: 'default' },
];

export const PlyrVideoPlayer: React.FC<PlyrVideoPlayerProps> = ({
    url,
    title,
    autoplay = false,
    poster,
    className = '',
    onEnded,
    previewWatermark,
}) => {
    const { settings } = useSettings();
    const { user } = useAuth();

    // Watermark configuration from Website Settings (or previewWatermark prop)
    const plyrSettings = settings?.plyr_settings;
    const isWatermarkActive = previewWatermark ? previewWatermark.enabled : (plyrSettings?.watermark_enabled ?? false);
    const watermarkFields = previewWatermark?.fields ?? plyrSettings?.watermark_fields ?? ['name', 'phone'];
    const watermarkOpacity = previewWatermark?.opacity ?? plyrSettings?.watermark_opacity ?? 35;
    const watermarkSpeed = previewWatermark?.speed ?? plyrSettings?.watermark_speed ?? 'normal';
    const watermarkFontSize = previewWatermark?.fontSize ?? plyrSettings?.watermark_font_size ?? 'small';
    const watermarkColor = previewWatermark?.color ?? plyrSettings?.watermark_color ?? '#ffffff';
    const watermarkStyle = previewWatermark?.style ?? plyrSettings?.watermark_style ?? 'badge';

    const targetUser = previewWatermark?.sampleUser || user;

    // Dynamically build watermark display text based on selected fields
    const dynamicParts: string[] = [];
    if (watermarkFields.includes('name')) {
        dynamicParts.push(targetUser?.name || 'Monologue Student');
    }
    if (watermarkFields.includes('email')) {
        dynamicParts.push(targetUser?.email || 'student@monologueedu.com');
    }
    if (watermarkFields.includes('phone')) {
        dynamicParts.push(targetUser?.phone || '01700000000');
    }
    if (watermarkFields.includes('reg_no')) {
        const reg = targetUser?.registration_number || (targetUser?.id ? `ID: ${targetUser.id}` : 'REG-2026');
        dynamicParts.push(reg);
    }

    const watermarkDisplayString = dynamicParts.length > 0 
        ? dynamicParts.join(' • ') 
        : (targetUser?.name || 'Monologue Edu');

    // Floating watermark coordinates (percentage coordinates)
    const [watermarkPos, setWatermarkPos] = useState({ x: 18, y: 22 });

    const speedConfig = {
        slow: { interval: 11000, transitionSec: 7 },
        normal: { interval: 7000, transitionSec: 4.5 },
        fast: { interval: 4000, transitionSec: 2.2 },
    }[watermarkSpeed] || { interval: 7000, transitionSec: 4.5 };

    useEffect(() => {
        if (!isWatermarkActive) return;

        const moveWatermark = () => {
            // Keep watermark comfortably within player boundaries (away from edges & bottom controls)
            const nextX = Math.floor(Math.random() * 58) + 8;
            const nextY = Math.floor(Math.random() * 60) + 10;
            setWatermarkPos({ x: nextX, y: nextY });
        };

        moveWatermark();
        const intervalId = setInterval(moveWatermark, speedConfig.interval);
        return () => clearInterval(intervalId);
    }, [isWatermarkActive, watermarkSpeed, speedConfig.interval]);

    const containerRef = useRef<HTMLDivElement>(null);
    const playerInstanceRef = useRef<Plyr | null>(null);
    const qualityMenuRef = useRef<HTMLDivElement>(null);
    const desiredSpeedRef = useRef<number>((() => {
        try {
            const saved = parseFloat(localStorage.getItem(SPEED_STORAGE_KEY) || '');
            return SPEED_OPTIONS.includes(saved) ? saved : 1;
        } catch (_) {
            return 1;
        }
    })());

    const [hasError, setHasError] = useState<string | null>(null);
    const [isHovered, setIsHovered] = useState(false);
    const [showCenterBtn, setShowCenterBtn] = useState(false);
    const showCenterBtnRef = useRef(false);
    const centerBtnTimerRef = useRef<NodeJS.Timeout | null>(null);
    const [isPlaying, setIsPlaying] = useState(false);
    const isPlayingRef = useRef(false);
    const [controlsVisible, setControlsVisible] = useState(true);
    const controlsVisibleRef = useRef(true);
    const [isFullscreen, setIsFullscreen] = useState(false);
    const [controlsEl, setControlsEl] = useState<Element | null>(null);
    const [qualityOpen, setQualityOpen] = useState(false);
    const [qualityToast, setQualityToast] = useState<string | null>(null);

    // Double-tap to seek refs & state (YouTube style)
    const singleTapTimerRef = useRef<NodeJS.Timeout | null>(null);
    const lastTapRef = useRef<{ time: number; x: number; y: number; side: 'left' | 'right' } | null>(null);
    const touchStartPosRef = useRef<{ x: number; y: number; time: number } | null>(null);
    const isTouchActionRef = useRef<boolean>(false);
    const [seekFeedback, setSeekFeedback] = useState<{
        side: 'left' | 'right';
        seconds: number;
        key: number;
    } | null>(null);
    const seekFeedbackTimerRef = useRef<NodeJS.Timeout | null>(null);

    useEffect(() => {
        return () => {
            if (singleTapTimerRef.current) clearTimeout(singleTapTimerRef.current);
            if (seekFeedbackTimerRef.current) clearTimeout(seekFeedbackTimerRef.current);
            if (centerBtnTimerRef.current) clearTimeout(centerBtnTimerRef.current);
        };
    }, []);

    const revealCenterBtn = useCallback((durationMs = 2200) => {
        showCenterBtnRef.current = true;
        setShowCenterBtn(true);
        if (centerBtnTimerRef.current) {
            clearTimeout(centerBtnTimerRef.current);
        }
        centerBtnTimerRef.current = setTimeout(() => {
            centerBtnTimerRef.current = null;
            showCenterBtnRef.current = false;
            setShowCenterBtn(false);
        }, durationMs);
    }, []);

    const hideCenterBtn = useCallback(() => {
        if (centerBtnTimerRef.current) {
            clearTimeout(centerBtnTimerRef.current);
            centerBtnTimerRef.current = null;
        }
        showCenterBtnRef.current = false;
        setShowCenterBtn(false);
    }, []);

    // Lock screen orientation to landscape on mobile devices
    const lockLandscape = useCallback(async () => {
        try {
            if (typeof window !== 'undefined' && window.innerWidth <= 900) {
                const orientation = screen?.orientation as any;
                if (orientation && typeof orientation.lock === 'function') {
                    await orientation.lock('landscape');
                }
            }
        } catch (_) {}
    }, []);

    // Unlock screen orientation back to normal device rotation
    const unlockOrientation = useCallback(() => {
        try {
            if (typeof window !== 'undefined') {
                const orientation = screen?.orientation as any;
                if (orientation && typeof orientation.unlock === 'function') {
                    orientation.unlock();
                }
            }
        } catch (_) {}
    }, []);

    // Sync fullscreen state from browser events
    useEffect(() => {
        const handleFsChange = () => {
            const fsEl = document.fullscreenElement || (document as any).webkitFullscreenElement;
            const isFs = Boolean(
                fsEl && containerRef.current && (containerRef.current.contains(fsEl) || fsEl.contains(containerRef.current))
            );
            setIsFullscreen(isFs);
            if (!isFs) {
                unlockOrientation();
            } else {
                lockLandscape();
            }
        };

        document.addEventListener('fullscreenchange', handleFsChange);
        document.addEventListener('webkitfullscreenchange', handleFsChange);
        return () => {
            document.removeEventListener('fullscreenchange', handleFsChange);
            document.removeEventListener('webkitfullscreenchange', handleFsChange);
        };
    }, [lockLandscape, unlockOrientation]);

    // Lock body scroll when mobile fullscreen is active
    useEffect(() => {
        if (isFullscreen) {
            document.body.style.overflow = 'hidden';
        } else {
            document.body.style.overflow = '';
        }
        return () => {
            document.body.style.overflow = '';
        };
    }, [isFullscreen]);

    const [currentQuality, setCurrentQuality] = useState<string>(() => {
        return localStorage.getItem(QUALITY_STORAGE_KEY) || '720p';
    });

    const youtubeId = extractYouTubeId(url);
    const vimeoId = !youtubeId ? extractVimeoId(url) : null;
    const isDirectVideo = !youtubeId && !vimeoId && url && (
        url.endsWith('.mp4') || url.endsWith('.webm') || url.endsWith('.ogg') || url.includes('/media/') || url.includes('/storage/')
    );

    // Apply quality to YouTube / HTML5 player instance
    const applyQuality = useCallback((qualityValue: string, player?: Plyr | null) => {
        const p = player || playerInstanceRef.current;
        if (!p) return;

        const opt = QUALITY_OPTIONS.find(o => o.value === qualityValue);
        const ytTarget = opt ? opt.ytLevel : 'default';

        const pAny = p as any;
        if (pAny.embed) {
            try {
                if (typeof pAny.embed.setPlaybackQuality === 'function') {
                    pAny.embed.setPlaybackQuality(ytTarget);
                }
                if (typeof pAny.embed.setPlaybackQualityRange === 'function') {
                    pAny.embed.setPlaybackQualityRange(ytTarget, ytTarget);
                }
            } catch (_) {}
        }
    }, []);

    // Handle user selecting a quality
    const handleQualitySelect = (value: string) => {
        setCurrentQuality(value);
        localStorage.setItem(QUALITY_STORAGE_KEY, value);
        setQualityOpen(false);

        applyQuality(value);

        const selectedOpt = QUALITY_OPTIONS.find(o => o.value === value);
        const label = selectedOpt ? `${selectedOpt.label} (${selectedOpt.detail})` : value;
        setQualityToast(`Video Quality: ${label}`);
        setTimeout(() => setQualityToast(null), 2400);
    };

    // Close quality dropdown when clicking outside
    useEffect(() => {
        const handleClickOutside = (e: MouseEvent) => {
            if (qualityMenuRef.current && !qualityMenuRef.current.contains(e.target as Node)) {
                setQualityOpen(false);
            }
        };
        if (qualityOpen) {
            document.addEventListener('mousedown', handleClickOutside);
        }
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
        };
    }, [qualityOpen]);

    useEffect(() => {
        setHasError(null);
        setControlsEl(null);
        isPlayingRef.current = false;
        setIsPlaying(false);
        controlsVisibleRef.current = true;
        setControlsVisible(true);
        hideCenterBtn();
        if (!containerRef.current) return;

        // Cleanup existing player instance if URL changed
        if (playerInstanceRef.current) {
            try {
                playerInstanceRef.current.destroy();
            } catch (_) {}
            playerInstanceRef.current = null;
        }

        // Target media element for Plyr
        const mediaElement = containerRef.current.querySelector('video, .plyr__video-embed');
        if (!mediaElement) return;

        try {
            const player = new Plyr(mediaElement as HTMLElement, {
                ratio: '16:9',
                fullscreen: {
                    enabled: true,
                    fallback: true,
                    iosNative: false,
                    container: '.plyr-protected-wrapper',
                },
                controls: [
                    'play-large',
                    'rewind',
                    'play',
                    'fast-forward',
                    'progress',
                    'current-time',
                    'duration',
                    'mute',
                    'volume',
                    'settings',
                    'pip',
                    'fullscreen',
                ],
                settings: ['speed'],
                speed: { selected: desiredSpeedRef.current, options: SPEED_OPTIONS },
                seekTime: 10,
                autoplay: autoplay,
                invertTime: false,
                toggleInvert: true,
                tooltips: { controls: true, seek: true },
                keyboard: { focused: true, global: false },
                clickToPlay: true,
                hideControls: true,
                resetOnEnd: false,
                captions: { active: false, language: 'auto', update: false },
                youtube: {
                    noCookie: true,
                    rel: 0,
                    showinfo: 0,
                    iv_load_policy: 3,
                    modestbranding: 1,
                    playsinline: 1,
                    controls: 0,
                    disablekb: 1,
                    cc_load_policy: 0,
                },
            });

            player.on('ready', () => {
                setHasError(null);
                // Locate Plyr controls container so we can portal the Quality Switcher directly inside
                const controls = containerRef.current?.querySelector('.plyr__controls');
                if (controls) {
                    setControlsEl(controls);
                }
                // Replace default arrow icons with circular 10s badges
                applyCustomSeekIcons(containerRef.current);
                setTimeout(() => applyCustomSeekIcons(containerRef.current), 50);
                setTimeout(() => applyCustomSeekIcons(containerRef.current), 300);

                // Apply saved quality without triggering player reload
                const savedQuality = localStorage.getItem(QUALITY_STORAGE_KEY) || '720p';
                applyQuality(savedQuality, player);

                // Sync & enforce saved playback speed
                const syncSpeedMenuIfEmpty = () => {
                    const pAny = player as any;
                    const speedPanel = pAny.elements?.settings?.panels?.speed;
                    const speedBtn = pAny.elements?.settings?.buttons?.speed;
                    const menuWrapper = pAny.elements?.settings?.menu;
                    const list = speedPanel?.querySelector('[role="menu"]');

                    if (pAny.isYouTube && pAny.embed && typeof pAny.embed.getAvailablePlaybackRates === 'function') {
                        try {
                            const ytRates: number[] = pAny.embed.getAvailablePlaybackRates() || [];
                            const validRates = ytRates.filter((r) => SPEED_OPTIONS.includes(r));
                            if (validRates.length > 1) {
                                pAny.options.speed = validRates;
                            }
                        } catch (_) {}
                    }

                    // Ensure Speed options are rendered if Plyr hid them because YouTube delayed rate reporting
                    if (list && list.children.length === 0 && (pAny.options?.speed?.length || 0) <= 1) {
                        pAny.options.speed = [...SPEED_OPTIONS];
                        SPEED_OPTIONS.forEach((spd) => {
                            const btn = document.createElement('button');
                            btn.type = 'button';
                            btn.className = 'plyr__control';
                            btn.setAttribute('role', 'menuitemradio');
                            btn.setAttribute('data-plyr', 'speed');
                            btn.setAttribute('value', String(spd));
                            btn.setAttribute('aria-checked', String(spd === desiredSpeedRef.current));
                            const span = document.createElement('span');
                            span.textContent = spd === 1 ? 'Normal' : `${spd}\u00d7`;
                            btn.appendChild(span);
                            btn.addEventListener('click', (ev) => {
                                ev.preventDefault();
                                ev.stopPropagation();
                                desiredSpeedRef.current = spd;
                                try {
                                    localStorage.setItem(SPEED_STORAGE_KEY, String(spd));
                                } catch (_) {}
                                Array.from(list.querySelectorAll('[role="menuitemradio"]')).forEach((n) => {
                                    n.setAttribute('aria-checked', n === btn ? 'true' : 'false');
                                });
                                player.speed = spd;
                                if (pAny.embed?.setPlaybackRate) {
                                    try { pAny.embed.setPlaybackRate(spd); } catch (_) {}
                                }
                                const labelEl = speedBtn?.querySelector('.plyr__menu__value');
                                if (labelEl) labelEl.innerHTML = spd === 1 ? 'Normal' : `${spd}&times;`;
                                const homePanel = pAny.elements?.settings?.panels?.home;
                                if (homePanel) {
                                    speedPanel.setAttribute('hidden', '');
                                    homePanel.removeAttribute('hidden');
                                }
                            });
                            list.appendChild(btn);
                        });
                        if (speedBtn) speedBtn.removeAttribute('hidden');
                        if (menuWrapper) menuWrapper.removeAttribute('hidden');
                    }
                };

                syncSpeedMenuIfEmpty();

                const applyDesiredSpeed = () => {
                    const targetSpeed = desiredSpeedRef.current;
                    if (!SPEED_OPTIONS.includes(targetSpeed)) return;
                    const pAny = player as any;
                    if (Math.abs((player.speed || 1) - targetSpeed) > 0.01) {
                        player.speed = targetSpeed;
                        if (pAny.embed && typeof pAny.embed.setPlaybackRate === 'function') {
                            try { pAny.embed.setPlaybackRate(targetSpeed); } catch (_) {}
                        }
                    }
                };

                applyDesiredSpeed();

                // Listen for clicks inside Plyr's speed menu so intended speed is captured reliably
                const speedPanelEl = (player as any).elements?.settings?.panels?.speed;
                if (speedPanelEl) {
                    speedPanelEl.addEventListener('click', (ev: Event) => {
                        const target = (ev.target as HTMLElement)?.closest?.('button[data-plyr="speed"]') as HTMLButtonElement | null;
                        if (!target) return;
                        const val = parseFloat(target.value);
                        if (SPEED_OPTIONS.includes(val)) {
                            desiredSpeedRef.current = val;
                            try {
                                localStorage.setItem(SPEED_STORAGE_KEY, String(val));
                            } catch (_) {}
                            const pAny = player as any;
                            if (pAny.embed && typeof pAny.embed.setPlaybackRate === 'function') {
                                try { pAny.embed.setPlaybackRate(val); } catch (_) {}
                            }
                        }
                    });
                }

                // Close quality dropdown if Plyr settings menu button is clicked
                const settingsBtn = containerRef.current?.querySelector('button[data-plyr="settings"]');
                if (settingsBtn) {
                    settingsBtn.addEventListener('click', () => {
                        setQualityOpen(false);
                    });
                }

                // Ensure closed captions / subtitles are permanently disabled
                try {
                    if (player.captions) {
                        player.captions.active = false;
                    }
                } catch (_) {}

                // Bind click on fullscreen button for direct user-activation orientation locking
                const fsBtn = containerRef.current?.querySelector('button[data-plyr="fullscreen"]');
                if (fsBtn) {
                    fsBtn.addEventListener('click', () => {
                        if (!player.fullscreen.active) {
                            lockLandscape();
                        } else {
                            unlockOrientation();
                        }
                    });
                }
            });

            player.on('controlsshown', () => {
                controlsVisibleRef.current = true;
                setControlsVisible(true);
                applyCustomSeekIcons(containerRef.current);
                if (isPlayingRef.current) {
                    if (centerBtnTimerRef.current) {
                        clearTimeout(centerBtnTimerRef.current);
                        centerBtnTimerRef.current = null;
                    }
                    showCenterBtnRef.current = true;
                    setShowCenterBtn(true);
                }
            });

            player.on('controlshidden', () => {
                controlsVisibleRef.current = false;
                setControlsVisible(false);
                hideCenterBtn();
            });

            player.on('play', () => {
                isPlayingRef.current = true;
                setIsPlaying(true);
            });

            player.on('playing', () => {
                isPlayingRef.current = true;
                setIsPlaying(true);
                // Re-apply user speed if YouTube reset playbackRate to 1x on play start
                const targetSpeed = desiredSpeedRef.current;
                const pAny = player as any;
                if (pAny.isYouTube && pAny.embed && typeof pAny.embed.getAvailablePlaybackRates === 'function') {
                    try {
                        const ytRates: number[] = pAny.embed.getAvailablePlaybackRates() || [];
                        const validRates = ytRates.filter((r) => SPEED_OPTIONS.includes(r));
                        if (validRates.length > 1 && pAny.elements?.settings?.buttons?.speed?.hidden) {
                            pAny.options.speed = validRates;
                            pAny.elements.settings.buttons.speed.removeAttribute('hidden');
                            pAny.elements.settings.menu?.removeAttribute('hidden');
                        }
                    } catch (_) {}
                }
                if (SPEED_OPTIONS.includes(targetSpeed) && Math.abs((player.speed || 1) - targetSpeed) > 0.01) {
                    player.speed = targetSpeed;
                    if (pAny.embed && typeof pAny.embed.setPlaybackRate === 'function') {
                        try { pAny.embed.setPlaybackRate(targetSpeed); } catch (_) {}
                    }
                }
            });

            player.on('ratechange', () => {
                const currentSpeed = Number(player.speed);
                if (SPEED_OPTIONS.includes(currentSpeed)) {
                    desiredSpeedRef.current = currentSpeed;
                    try {
                        localStorage.setItem(SPEED_STORAGE_KEY, String(currentSpeed));
                    } catch (_) {}
                }
            });

            player.on('pause', () => {
                isPlayingRef.current = false;
                setIsPlaying(false);
                controlsVisibleRef.current = true;
                setControlsVisible(true);
            });

            player.on('ended', () => {
                isPlayingRef.current = false;
                setIsPlaying(false);
                controlsVisibleRef.current = true;
                setControlsVisible(true);
                hideCenterBtn();
                if (onEnded) {
                    onEnded();
                }
            });

            player.on('enterfullscreen', () => {
                setIsFullscreen(true);
                hideCenterBtn();
                lockLandscape();
            });

            player.on('exitfullscreen', () => {
                setIsFullscreen(false);
                hideCenterBtn();
                unlockOrientation();
            });

            player.on('error', (event: any) => {
                const code = event?.detail?.code;
                if (code === 101 || code === 150) {
                    setHasError('The owner has restricted playback of this video on embedded sites.');
                } else if (code === 100) {
                    setHasError('This video has been removed or set to private on YouTube.');
                }
            });

            playerInstanceRef.current = player;
        } catch (err) {
            console.error('Failed to initialize Plyr player', err);
        }

        return () => {
            if (playerInstanceRef.current) {
                try {
                    playerInstanceRef.current.destroy();
                } catch (_) {}
                playerInstanceRef.current = null;
            }
            setControlsEl(null);
        };
    }, [url, autoplay, youtubeId, vimeoId, lockLandscape, unlockOrientation]);

    // Handle tap & double-tap seeking (-10s on left, +10s on right, YouTube style)
    const processTap = useCallback((clientX: number, clientY: number, target: HTMLElement, isTouch = false) => {
        // If Settings or Quality menu is open, dismiss it cleanly instead of toggling play/pause
        const openPlyrMenu = containerRef.current?.querySelector('.plyr--menu-open');
        if (openPlyrMenu || qualityOpen) {
            if (qualityOpen) setQualityOpen(false);
            if (openPlyrMenu) {
                const settingsBtn = openPlyrMenu.querySelector('button[data-plyr="settings"]') as HTMLButtonElement | null;
                if (settingsBtn && settingsBtn.getAttribute('aria-expanded') === 'true') {
                    settingsBtn.click();
                }
            }
            return;
        }

        const rect = target.getBoundingClientRect();
        const width = target.clientWidth || rect.width;

        // Calculate local X in element coordinates
        const x = clientX - rect.left;
        const y = clientY - rect.top;
        const now = Date.now();

        // Left 42% = Rewind 10s, Right 42% = Forward 10s, Center 16% = Fullscreen toggle
        const isLeft = x < width * 0.42;
        const isRight = x > width * 0.58;

        const lastTap = lastTapRef.current;
        const isDoubleTap = Boolean(
            lastTap &&
            (now - lastTap.time) < 340 &&
            Math.abs(x - lastTap.x) < 120 &&
            Math.abs(y - lastTap.y) < 120
        );

        if (isDoubleTap) {
            // Cancel pending single tap action so video playback does not stutter
            if (singleTapTimerRef.current) {
                clearTimeout(singleTapTimerRef.current);
                singleTapTimerRef.current = null;
            }

            if (isLeft || isRight) {
                hideCenterBtn();
                const side: 'left' | 'right' = isLeft ? 'left' : 'right';
                const player = playerInstanceRef.current;

                if (player) {
                    if (side === 'left') {
                        if (typeof player.rewind === 'function') {
                            player.rewind(10);
                        } else {
                            player.currentTime = Math.max(0, (player.currentTime || 0) - 10);
                        }
                    } else {
                        if (typeof player.forward === 'function') {
                            player.forward(10);
                        } else {
                            player.currentTime = Math.min(player.duration || Infinity, (player.currentTime || 0) + 10);
                        }
                    }
                }

                // Show animated ripple feedback pill with accumulated seconds if tapped rapidly
                setSeekFeedback((prev) => {
                    const nextSec = (prev && prev.side === side && (now - (lastTap?.time || 0)) < 650)
                        ? prev.seconds + 10
                        : 10;
                    return {
                        side,
                        seconds: nextSec,
                        key: now,
                    };
                });

                if (seekFeedbackTimerRef.current) {
                    clearTimeout(seekFeedbackTimerRef.current);
                }
                seekFeedbackTimerRef.current = setTimeout(() => {
                    setSeekFeedback(null);
                }, 750);

                lastTapRef.current = { time: now, x, y, side };
                return;
            } else {
                // Double tap in the center toggles fullscreen
                const player = playerInstanceRef.current;
                if (player) {
                    if (!player.fullscreen.active) {
                        lockLandscape();
                    } else {
                        unlockOrientation();
                    }
                    player.fullscreen.toggle();
                }
                lastTapRef.current = null;
                return;
            }
        }

        // Record first tap coordinates
        lastTapRef.current = { time: now, x, y, side: isLeft ? 'left' : 'right' };

        // Delay single tap slightly to allow double-tap detection
        if (singleTapTimerRef.current) {
            clearTimeout(singleTapTimerRef.current);
        }

        singleTapTimerRef.current = setTimeout(() => {
            singleTapTimerRef.current = null;
            const player = playerInstanceRef.current;
            if (!player) return;

            // On mobile tap: if center Play/Pause button or controls are hidden, reveal them first
            if (isTouch && (!showCenterBtnRef.current || (isPlayingRef.current && !controlsVisibleRef.current))) {
                controlsVisibleRef.current = true;
                setControlsVisible(true);
                if (isPlayingRef.current) {
                    if (centerBtnTimerRef.current) {
                        clearTimeout(centerBtnTimerRef.current);
                        centerBtnTimerRef.current = null;
                    }
                    showCenterBtnRef.current = true;
                    setShowCenterBtn(true);
                } else {
                    revealCenterBtn(2200);
                }
                try {
                    (player as any).toggleControls?.(true);
                } catch (_) {}
                return;
            }

            // Otherwise toggle play/pause
            const wasPlaying = isPlayingRef.current;
            player.togglePlay();
            if (wasPlaying) {
                revealCenterBtn(1800);
            } else if (centerBtnTimerRef.current) {
                clearTimeout(centerBtnTimerRef.current);
                centerBtnTimerRef.current = null;
            }
        }, 220);
    }, [qualityOpen, lockLandscape, unlockOrientation, revealCenterBtn, hideCenterBtn]);

    const handleTouchStart = useCallback((e: React.TouchEvent<HTMLDivElement>) => {
        if (e.touches.length === 1) {
            const touch = e.touches[0];
            touchStartPosRef.current = { x: touch.clientX, y: touch.clientY, time: Date.now() };
            isTouchActionRef.current = true;
        }
    }, []);

    const handleTouchEnd = useCallback((e: React.TouchEvent<HTMLDivElement>) => {
        if (touchStartPosRef.current && e.changedTouches.length === 1) {
            const touch = e.changedTouches[0];
            const dx = Math.abs(touch.clientX - touchStartPosRef.current.x);
            const dy = Math.abs(touch.clientY - touchStartPosRef.current.y);
            const dt = Date.now() - touchStartPosRef.current.time;

            if (dx < 30 && dy < 30 && dt < 450) {
                processTap(touch.clientX, touch.clientY, e.currentTarget, true);
            }
            touchStartPosRef.current = null;
        }
    }, [processTap]);

    const handleClick = useCallback((e: React.MouseEvent<HTMLDivElement>) => {
        // If touched recently on mobile, skip duplicate synthetic click
        if (isTouchActionRef.current) {
            setTimeout(() => {
                isTouchActionRef.current = false;
            }, 500);
            return;
        }
        processTap(e.clientX, e.clientY, e.currentTarget, false);
    }, [processTap]);

    // Keydown shortcuts when container is focused or hovered
    const handleKeyDown = (e: React.KeyboardEvent) => {
        if (!playerInstanceRef.current) return;
        const player = playerInstanceRef.current;

        switch (e.key) {
            case ' ':
            case 'k':
            case 'K':
                e.preventDefault();
                player.togglePlay();
                break;
            case 'ArrowLeft':
            case 'j':
            case 'J':
                e.preventDefault();
                player.rewind(10);
                break;
            case 'ArrowRight':
            case 'l':
            case 'L':
                e.preventDefault();
                player.forward(10);
                break;
            case 'f':
            case 'F':
                e.preventDefault();
                player.fullscreen.toggle();
                break;
            case 'm':
            case 'M':
                e.preventDefault();
                player.muted = !player.muted;
                break;
        }
    };

    if (!url) {
        return (
            <div className={`w-full aspect-video bg-slate-900 flex items-center justify-center text-slate-500 text-xs ${className}`}>
                Video link not found
            </div>
        );
    }


    return (
        <div 
            tabIndex={0}
            onKeyDown={handleKeyDown}
            onPointerEnter={(e) => {
                if (e.pointerType === 'mouse') {
                    setIsHovered(true);
                    if (isPlayingRef.current) {
                        if (controlsVisibleRef.current) {
                            if (centerBtnTimerRef.current) {
                                clearTimeout(centerBtnTimerRef.current);
                                centerBtnTimerRef.current = null;
                            }
                            showCenterBtnRef.current = true;
                            setShowCenterBtn(true);
                        }
                    } else {
                        revealCenterBtn(2200);
                    }
                }
            }}
            onPointerMove={(e) => {
                if (e.pointerType === 'mouse') {
                    if (!isHovered) setIsHovered(true);
                    if (isPlayingRef.current) {
                        if (controlsVisibleRef.current) {
                            if (centerBtnTimerRef.current) {
                                clearTimeout(centerBtnTimerRef.current);
                                centerBtnTimerRef.current = null;
                            }
                            showCenterBtnRef.current = true;
                            setShowCenterBtn(true);
                        }
                    } else {
                        revealCenterBtn(2200);
                    }
                }
            }}
            onPointerLeave={(e) => {
                if (e.pointerType === 'mouse') {
                    setIsHovered(false);
                    hideCenterBtn();
                }
            }}
            className={`relative w-full aspect-video bg-black overflow-hidden select-none outline-none plyr-protected-wrapper ${isFullscreen ? 'plyr-mobile-fullscreen-active' : ''} ${className}`}
            onContextMenu={(e) => {
                // Strictly block context menu so user cannot copy video URL or inspect frame
                e.preventDefault();
                e.stopPropagation();
                return false;
            }}
        >
            <div ref={containerRef} className="w-full h-full relative" key={url}>
                {youtubeId ? (
                    /* YouTube Plyr Embed with Protected Pointer Events */
                    <div className="plyr__video-embed w-full h-full">
                        <iframe
                            src={`https://www.youtube-nocookie.com/embed/${youtubeId}?controls=0&modestbranding=1&rel=0&iv_load_policy=3&showinfo=0&disablekb=1&playsinline=1&enablejsapi=1&cc_load_policy=0&origin=${typeof window !== 'undefined' ? encodeURIComponent(window.location.origin) : ''}`}
                            allowFullScreen
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                            referrerPolicy="strict-origin-when-cross-origin"
                            title={title || 'Video Player'}
                            className="w-full h-full pointer-events-none"
                        />
                    </div>
                ) : vimeoId ? (
                    /* Vimeo Plyr Embed */
                    <div className="plyr__video-embed w-full h-full">
                        <iframe
                            src={`https://player.vimeo.com/video/${vimeoId}?loop=false&byline=false&portrait=false&title=false&speed=true&transparent=0&gesture=media`}
                            allowFullScreen
                            allow="autoplay"
                            title={title || 'Video Player'}
                            className="w-full h-full pointer-events-none"
                        />
                    </div>
                ) : (
                    /* Direct HTML5 Video (mp4, webm, etc.) */
                    <video
                        playsInline
                        controls
                        poster={poster}
                        src={url}
                        className="w-full h-full object-contain"
                    >
                        <source src={url} type="video/mp4" />
                    </video>
                )}

                {/* Top Shield Mask: Smoothly conceals YouTube native title & top controls with custom lesson title */}
                {(youtubeId || vimeoId) && (
                    <div 
                        className={`absolute top-0 left-0 right-0 h-10 sm:h-16 z-[12] pointer-events-none bg-gradient-to-b from-black/95 via-black/45 to-transparent flex items-start px-3 sm:px-4 pt-2 sm:pt-3 transition-opacity duration-300 ${
                            !isPlaying || controlsVisible || isHovered ? 'opacity-100' : 'opacity-0'
                        }`}
                    >
                        {title && (
                            <span className="text-[11px] sm:text-xs font-semibold text-white/95 drop-shadow-md truncate max-w-[85%] tracking-wide">
                                {title}
                            </span>
                        )}
                    </div>
                )}

                {/* Soft Bottom-Right Mask: Elegantly softens YouTube corner watermark during pause without ugly hard black boxes */}
                {(youtubeId || vimeoId) && (
                    <div 
                        className={`absolute bottom-0 right-0 w-24 sm:w-36 h-10 sm:h-16 z-[12] pointer-events-none bg-gradient-to-tl from-black/80 via-black/25 to-transparent transition-opacity duration-300 ${
                            !isPlaying || controlsVisible || isHovered ? 'opacity-100' : 'opacity-0'
                        }`}
                    />
                )}

                {/* Quality Change Toast Notification */}
                {qualityToast && (
                    <div className="absolute top-12 left-1/2 -translate-x-1/2 z-30 px-3.5 py-1.5 rounded-full bg-slate-900/95 text-white text-xs font-semibold shadow-2xl backdrop-blur-md border border-slate-700/80 flex items-center gap-2 pointer-events-none transition-all">
                        <Check className="w-3.5 h-3.5 text-emerald-400 shrink-0" />
                        <span>{qualityToast}</span>
                    </div>
                )}

                {/* Video Tap & Click Interceptor Overlay with Double-Tap to Seek (Left -10s, Right +10s, YouTube style) */}
                <div 
                    onTouchStart={handleTouchStart}
                    onTouchEnd={handleTouchEnd}
                    onClick={handleClick}
                    className="absolute inset-x-0 top-0 bottom-12 sm:bottom-16 z-[24] cursor-pointer select-none plyr-tap-overlay"
                    title={title || 'Video Player'}
                />

                {/* Double Tap Seek Feedback - YouTube Style Ripple Arcs (Vertically centered level with play/pause button) */}
                {seekFeedback && seekFeedback.side === 'left' && (
                    <div 
                        key={`rewind-${seekFeedback.key}`}
                        className="absolute left-0 inset-y-0 w-[45%] z-[26] pointer-events-none flex items-center justify-center bg-sky-500/10 backdrop-blur-[1px] rounded-r-[140px] animate-seek-ripple"
                    >
                        <div className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 flex flex-col items-center justify-center text-white drop-shadow-[0_2px_8px_rgba(0,0,0,0.8)] select-none">
                            <div className="w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-slate-950/80 border border-white/20 mb-1.5 flex items-center justify-center shadow-2xl backdrop-blur-md">
                                <RotateCcw className="w-7 h-7 sm:w-8 sm:h-8 text-white" />
                            </div>
                            <span className="text-xs sm:text-sm font-bold tracking-wider text-white bg-slate-950/90 px-3 py-0.5 rounded-full backdrop-blur-md border border-white/20 shadow-lg">
                                -{seekFeedback.seconds}s
                            </span>
                        </div>
                    </div>
                )}

                {seekFeedback && seekFeedback.side === 'right' && (
                    <div 
                        key={`forward-${seekFeedback.key}`}
                        className="absolute right-0 inset-y-0 w-[45%] z-[26] pointer-events-none flex items-center justify-center bg-sky-500/10 backdrop-blur-[1px] rounded-l-[140px] animate-seek-ripple"
                    >
                        <div className="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 flex flex-col items-center justify-center text-white drop-shadow-[0_2px_8px_rgba(0,0,0,0.8)] select-none">
                            <div className="w-14 h-14 sm:w-16 sm:h-16 rounded-full bg-slate-950/80 border border-white/20 mb-1.5 flex items-center justify-center shadow-2xl backdrop-blur-md">
                                <RotateCw className="w-7 h-7 sm:w-8 sm:h-8 text-white" />
                            </div>
                            <span className="text-xs sm:text-sm font-bold tracking-wider text-white bg-slate-950/90 px-3 py-0.5 rounded-full backdrop-blur-md border border-white/20 shadow-lg">
                                +{seekFeedback.seconds}s
                            </span>
                        </div>
                    </div>
                )}

                {/* Center Play/Pause Button (Only shown on mouse hover/move or mobile tap, auto-hides when idle) */}
                <div 
                    onTouchStart={(e) => e.stopPropagation()}
                    onTouchEnd={(e) => e.stopPropagation()}
                    className={`absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 z-[28] transition-all duration-200 ${
                        showCenterBtn
                            ? 'opacity-100 scale-100 pointer-events-auto' 
                            : 'opacity-0 scale-75 pointer-events-none'
                    }`}
                >
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            if (qualityOpen) setQualityOpen(false);
                            const openPlyrMenu = containerRef.current?.querySelector('.plyr--menu-open');
                            if (openPlyrMenu) {
                                const settingsBtn = openPlyrMenu.querySelector('button[data-plyr="settings"]') as HTMLButtonElement | null;
                                if (settingsBtn && settingsBtn.getAttribute('aria-expanded') === 'true') {
                                    settingsBtn.click();
                                }
                            }
                            const wasPlaying = isPlayingRef.current;
                            if (playerInstanceRef.current) {
                                playerInstanceRef.current.togglePlay();
                            }
                            if (wasPlaying) {
                                revealCenterBtn(1800);
                            } else if (centerBtnTimerRef.current) {
                                clearTimeout(centerBtnTimerRef.current);
                                centerBtnTimerRef.current = null;
                            }
                        }}
                        className="w-11 h-11 sm:w-14 sm:h-14 md:w-16 md:h-16 lg:w-[72px] lg:h-[72px] rounded-full bg-slate-950/75 hover:bg-sky-600 active:scale-90 text-white flex items-center justify-center backdrop-blur-md border border-white/25 shadow-2xl transition-all duration-150 cursor-pointer group touch-manipulation"
                        aria-label={isPlaying ? 'Pause' : 'Play'}
                    >
                        {isPlaying ? (
                            <Pause className="w-5 h-5 sm:w-6 sm:h-6 md:w-7 md:h-7 lg:w-8 lg:h-8 text-white fill-white transition-transform group-hover:scale-110" />
                        ) : (
                            <Play className="w-5 h-5 sm:w-6 sm:h-6 md:w-7 md:h-7 lg:w-8 lg:h-8 text-white fill-white ml-0.5 sm:ml-1 transition-transform group-hover:scale-110" />
                        )}
                    </button>
                </div>

                {/* Dynamic Floating Watermark ("douraite thakbe" anti-screen recording deterrent) - Pure Text, No Background, No Icon */}
                {isWatermarkActive && watermarkDisplayString && (
                    <div 
                        aria-hidden="true"
                        className="absolute pointer-events-none select-none z-[15] will-change-transform text-white drop-shadow-[0_2px_4px_rgba(0,0,0,0.95)]"
                        style={{
                            left: `${watermarkPos.x}%`,
                            top: `${watermarkPos.y}%`,
                            opacity: (watermarkOpacity ?? 35) / 100,
                            fontSize: watermarkFontSize === 'xs' ? '11px' : watermarkFontSize === 'medium' ? '15px' : '13px',
                            color: watermarkColor || '#ffffff',
                            fontWeight: 700,
                            letterSpacing: '0.03em',
                            transition: `left ${speedConfig.transitionSec}s cubic-bezier(0.25, 1, 0.5, 1), top ${speedConfig.transitionSec}s cubic-bezier(0.25, 1, 0.5, 1), opacity 0.4s ease`,
                        }}
                    >
                        <span className="whitespace-nowrap">
                            {watermarkDisplayString}
                        </span>
                    </div>
                )}

                {hasError && (
                    <div className="absolute inset-0 z-30 bg-slate-950/95 flex flex-col items-center justify-center p-6 text-center text-white space-y-2">
                        <AlertCircle className="w-8 h-8 text-rose-500" />
                        <p className="text-sm font-semibold">{hasError}</p>
                        <p className="text-xs text-slate-400">Please verify whether the video is public/unlisted and embedding is enabled on YouTube.</p>
                    </div>
                )}
            </div>

            {/* Quality Switcher Badge Button - Portaled directly into Plyr's control bar */}
            {controlsEl && createPortal(
                <div 
                    ref={qualityMenuRef} 
                    className="plyr__controls__item plyr__quality-container relative inline-flex items-center"
                    style={{ order: 50 }}
                >
                    <button
                        type="button"
                        onClick={(e) => {
                            e.stopPropagation();
                            const openPlyrMenu = containerRef.current?.querySelector('.plyr--menu-open');
                            if (openPlyrMenu) {
                                const settingsBtn = openPlyrMenu.querySelector('button[data-plyr="settings"]') as HTMLButtonElement | null;
                                if (settingsBtn && settingsBtn.getAttribute('aria-expanded') === 'true') {
                                    settingsBtn.click();
                                }
                            }
                            setQualityOpen((prev) => !prev);
                        }}
                        className="plyr__control !h-7 !px-2.5 !py-0.5 !rounded-md !bg-white/10 hover:!bg-sky-600 !text-white !font-bold !text-[11px] flex items-center gap-1 transition-all border border-white/10"
                        title="Video Quality"
                        aria-label="Quality settings"
                    >
                        <span className="tracking-wider">
                            {currentQuality === 'auto' ? 'AUTO' : currentQuality.toUpperCase()}
                        </span>
                    </button>

                    {qualityOpen && (
                        <div 
                            className="absolute bottom-full right-0 mb-3 w-44 max-h-40 sm:max-h-60 overflow-y-auto bg-slate-900/98 backdrop-blur-xl border border-slate-700/80 rounded-xl shadow-2xl py-1.5 z-50 text-xs font-semibold text-slate-200"
                            onClick={(e) => e.stopPropagation()}
                        >
                            <div className="px-3 py-1.5 text-[10px] font-bold uppercase tracking-wider text-slate-400 border-b border-slate-800 flex items-center justify-between">
                                <span>Video Quality</span>
                                <span className="text-[9px] text-sky-400 font-bold">QUALITY</span>
                            </div>
                            <div className="py-1">
                                {QUALITY_OPTIONS.map((item) => (
                                    <button
                                        key={item.value}
                                        type="button"
                                        onClick={() => handleQualitySelect(item.value)}
                                        className={`w-full px-3 py-2 text-left flex items-center justify-between hover:bg-sky-600/30 hover:text-white transition-colors text-xs ${
                                            currentQuality === item.value 
                                                ? 'text-sky-400 font-bold bg-sky-500/10' 
                                                : 'text-slate-300'
                                        }`}
                                    >
                                        <div className="flex items-center gap-2">
                                            <span className="font-bold">{item.label}</span>
                                            <span className="text-[10px] text-slate-400 font-normal">
                                                ({item.detail})
                                            </span>
                                        </div>
                                        {currentQuality === item.value && (
                                            <Check className="w-3.5 h-3.5 text-sky-400" />
                                        )}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                </div>,
                controlsEl
            )}

            {/* Custom SVG Symbol Overrides for Plyr Rewind & Fast-Forward (10s Circular Badge) */}
            <svg xmlns="http://www.w3.org/2000/svg" style={{ display: 'none' }}>
                <defs>
                    <symbol id="plyr-rewind" viewBox="0 0 24 24">
                        <path d="M 12 4.5 A 7.5 7.5 0 1 0 18.2 8.2" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" fill="none" />
                        <polygon points="12.5,1.5 7.5,4.5 12.5,7.5" fill="currentColor" stroke="none" />
                        <text x="12" y="14.6" textAnchor="middle" fontSize="7.5" fontFamily="system-ui, -apple-system, sans-serif" fontWeight="800" fill="currentColor" stroke="none" letterSpacing="-0.5px">10</text>
                    </symbol>
                    <symbol id="plyr-fast-forward" viewBox="0 0 24 24">
                        <path d="M 12 4.5 A 7.5 7.5 0 1 1 5.8 8.2" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" fill="none" />
                        <polygon points="11.5,1.5 16.5,4.5 11.5,7.5" fill="currentColor" stroke="none" />
                        <text x="12" y="14.6" textAnchor="middle" fontSize="7.5" fontFamily="system-ui, -apple-system, sans-serif" fontWeight="800" fill="currentColor" stroke="none" letterSpacing="-0.5px">10</text>
                    </symbol>
                </defs>
            </svg>

            {/* Optimized Plyr Theme & Bottom Control Anchoring */}
            <style>{`
                /* Responsive Base & Container */
                .plyr-protected-wrapper {
                    width: 100% !important;
                    max-width: 100% !important;
                    max-height: 100% !important;
                    position: relative !important;
                    aspect-ratio: 16 / 9 !important;
                }

                .plyr-protected-wrapper .plyr,
                .plyr-protected-wrapper .plyr__video-wrapper {
                    width: 100% !important;
                    height: 100% !important;
                    max-height: 100% !important;
                    position: relative !important;
                }

                /* Ensure YouTube/Vimeo embed accurately scales and fills 100% of 16:9 container without double-aspect-ratio blowing up height */
                .plyr-protected-wrapper .plyr__video-embed {
                    width: 100% !important;
                    height: 100% !important;
                    padding-bottom: 0 !important;
                    position: absolute !important;
                    top: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    bottom: 0 !important;
                }

                .plyr-protected-wrapper .plyr__video-embed iframe {
                    width: 100% !important;
                    height: 100% !important;
                    top: 0 !important;
                    left: 0 !important;
                    position: absolute !important;
                    border: 0 !important;
                    pointer-events: none !important;
                }

                /* Fullscreen support on mobile & desktop */
                .plyr-protected-wrapper.plyr-mobile-fullscreen-active,
                .plyr-protected-wrapper.plyr--fullscreen-active,
                .plyr-protected-wrapper:fullscreen,
                .plyr-protected-wrapper:-webkit-full-screen {
                    position: fixed !important;
                    top: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    bottom: 0 !important;
                    width: 100vw !important;
                    height: 100vh !important;
                    z-index: 9999999 !important;
                    background: #000 !important;
                    aspect-ratio: unset !important;
                    max-width: none !important;
                    max-height: none !important;
                    overflow: hidden !important;
                }

                /* Do NOT create a z-index stacking context on .plyr itself so .plyr__controls & menus sit above tap/center overlays */
                .plyr-protected-wrapper .plyr,
                .plyr-protected-wrapper .plyr--fullscreen-active {
                    position: absolute !important;
                    top: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    bottom: 0 !important;
                    width: 100% !important;
                    height: 100% !important;
                    max-height: none !important;
                    z-index: auto !important;
                }

                /* Plyr video embed & poster stay underneath custom overlays */
                .plyr-protected-wrapper .plyr__video-wrapper,
                .plyr-protected-wrapper .plyr__video-embed,
                .plyr-protected-wrapper .plyr__poster {
                    position: absolute !important;
                    top: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    bottom: 0 !important;
                    width: 100% !important;
                    height: 100% !important;
                    max-height: none !important;
                    z-index: 1 !important;
                }

                /* Custom Tap & Click Overlay must be active and above video in all view modes */
                .plyr-protected-wrapper .plyr-tap-overlay {
                    position: absolute !important;
                    top: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    bottom: 44px !important;
                    z-index: 24 !important;
                    pointer-events: auto !important;
                    cursor: pointer !important;
                }

                /* Controls bar inside Plyr must sit above tap overlay & center play/pause button */
                .plyr-protected-wrapper .plyr__controls {
                    z-index: 35 !important;
                    pointer-events: auto !important;
                }

                /* YouTube-style auto-rotation to landscape on mobile portrait when fullscreen */
                @media (max-width: 900px) and (orientation: portrait) {
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active {
                        position: fixed !important;
                        top: 0 !important;
                        left: 0 !important;
                        width: 100vh !important;
                        height: 100vw !important;
                        transform: rotate(90deg) translateY(-100%) !important;
                        transform-origin: top left !important;
                        z-index: 9999999 !important;
                        background: #000 !important;
                        overflow: hidden !important;
                        aspect-ratio: unset !important;
                        max-width: none !important;
                        max-height: none !important;
                    }
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active .plyr,
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active .plyr--fullscreen-active {
                        position: absolute !important;
                        width: 100% !important;
                        height: 100% !important;
                        max-height: none !important;
                        z-index: auto !important;
                        transform: none !important;
                    }
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active .plyr__video-wrapper,
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active .plyr__video-embed {
                        position: absolute !important;
                        width: 100% !important;
                        height: 100% !important;
                        max-height: none !important;
                        z-index: 1 !important;
                        transform: none !important;
                    }
                    .plyr-protected-wrapper.plyr-mobile-fullscreen-active .plyr-tap-overlay {
                        position: absolute !important;
                        top: 0 !important;
                        left: 0 !important;
                        right: 0 !important;
                        bottom: 44px !important;
                        z-index: 24 !important;
                        pointer-events: auto !important;
                    }
                }

                /* Control Cluster firmly on the far left: Rewind 10s (left), Play/Pause (center), Forward 10s (right) */
                .plyr-protected-wrapper .plyr__control[data-plyr="rewind"] {
                    order: -3 !important;
                    margin-right: 2px !important;
                }
                .plyr-protected-wrapper .plyr__control[data-plyr="play"] {
                    order: -2 !important;
                    margin-right: 2px !important;
                }
                .plyr-protected-wrapper .plyr__control[data-plyr="fast-forward"] {
                    order: -1 !important;
                    margin-right: 8px !important;
                }

                .plyr-protected-wrapper .plyr__control[data-plyr="rewind"] svg,
                .plyr-protected-wrapper .plyr__control[data-plyr="fast-forward"] svg,
                .plyr-protected-wrapper .plyr__custom-seek-icon {
                    width: 20px !important;
                    height: 20px !important;
                    display: block !important;
                }

                /* Ensure Fullscreen is at the extreme right */
                .plyr-protected-wrapper .plyr__control[data-plyr="fullscreen"] {
                    order: 99 !important;
                    margin-left: 2px !important;
                }

                .plyr-protected-wrapper .plyr__quality-container {
                    order: 50 !important;
                    z-index: 45 !important;
                }

                /* Mobile tap and touch responsiveness */
                .plyr-protected-wrapper,
                .plyr-protected-wrapper .plyr__control,
                .plyr-protected-wrapper button {
                    touch-action: manipulation;
                    -webkit-tap-highlight-color: transparent;
                }

                /* Strictly suppress captions/subtitles across the player */
                .plyr-protected-wrapper .plyr__captions,
                .plyr-protected-wrapper .plyr--video .plyr__captions,
                .plyr-protected-wrapper .plyr__caption,
                .plyr-protected-wrapper ::cue {
                    display: none !important;
                    opacity: 0 !important;
                    visibility: hidden !important;
                    pointer-events: none !important;
                }

                /* Force Plyr control bar firmly to the BOTTOM of the video container */
                .plyr-protected-wrapper .plyr--video .plyr__controls {
                    position: absolute !important;
                    bottom: 0 !important;
                    left: 0 !important;
                    right: 0 !important;
                    z-index: 35 !important;
                    display: flex !important;
                    align-items: center !important;
                    gap: 6px !important;
                    padding: 16px 16px 12px 16px !important;
                    background: linear-gradient(to top, rgba(10, 15, 29, 0.95) 0%, rgba(10, 15, 29, 0.6) 65%, transparent 100%) !important;
                    pointer-events: auto !important;
                    transition: opacity 0.3s cubic-bezier(0.4, 0, 0.2, 1), transform 0.3s cubic-bezier(0.4, 0, 0.2, 1) !important;
                }

                /* Smooth auto-hide when video is playing (never hide while settings menu is open) */
                .plyr-protected-wrapper .plyr--video.plyr--hide-controls:not(.plyr--menu-open) .plyr__controls {
                    opacity: 0 !important;
                    pointer-events: none !important;
                    transform: translateY(100%) !important;
                }

                .plyr-protected-wrapper .plyr--video.plyr--menu-open .plyr__controls {
                    opacity: 1 !important;
                    pointer-events: auto !important;
                    transform: translateY(0) !important;
                }

                /* Progress bar container: stretches horizontally between buttons */
                .plyr-protected-wrapper .plyr__controls .plyr__progress__container {
                    flex: 1 1 auto !important;
                    min-width: 60px !important;
                    margin: 0 4px !important;
                    padding: 0 !important;
                }

                /* Custom Plyr theme color (Sky-600 #0284c7) */
                .plyr-protected-wrapper .plyr--full-ui input[type="range"] {
                    color: #0284c7 !important;
                    cursor: pointer !important;
                }

                .plyr-protected-wrapper .plyr--full-ui input[type="range"]::-webkit-slider-thumb {
                    box-shadow: 0 0 10px rgba(2, 132, 199, 0.7) !important;
                    transition: transform 0.15s ease !important;
                }

                .plyr-protected-wrapper .plyr--full-ui input[type="range"]:hover::-webkit-slider-thumb {
                    transform: scale(1.3) !important;
                }

                /* Suppress Plyr's default center play button in favor of our custom React Play/Pause toggle */
                .plyr-protected-wrapper .plyr__control--overlaid {
                    display: none !important;
                }

                /* YouTube-style double tap seek ripple animation */
                @keyframes seekRipple {
                    0% {
                        opacity: 0;
                        transform: scale(0.92);
                    }
                    25% {
                        opacity: 1;
                        transform: scale(1);
                    }
                    70% {
                        opacity: 1;
                        transform: scale(1);
                    }
                    100% {
                        opacity: 0;
                        transform: scale(1.05);
                    }
                }

                .animate-seek-ripple {
                    animation: seekRipple 0.7s cubic-bezier(0.16, 1, 0.3, 1) forwards;
                }

                /* Control buttons styling */
                .plyr-protected-wrapper .plyr__control {
                    border-radius: 8px !important;
                    transition: all 0.15s ease !important;
                    color: #f1f5f9 !important;
                }

                .plyr-protected-wrapper .plyr__control:hover {
                    background: rgba(255, 255, 255, 0.15) !important;
                    color: #ffffff !important;
                }

                .plyr-protected-wrapper .plyr__control:focus-visible {
                    outline: 2px solid #38bdf8 !important;
                    outline-offset: 2px !important;
                }

                /* Typography for time indicators */
                .plyr-protected-wrapper .plyr__time {
                    font-size: 12px !important;
                    font-weight: 600 !important;
                    font-variant-numeric: tabular-nums !important;
                    color: #cbd5e1 !important;
                    padding: 0 4px !important;
                }

                /* Settings popup menu with glassmorphism */
                .plyr-protected-wrapper .plyr__menu__container {
                    background: rgba(15, 23, 42, 0.98) !important;
                    border: 1px solid rgba(51, 65, 85, 0.75) !important;
                    border-radius: 12px !important;
                    box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.6) !important;
                    backdrop-filter: blur(12px) !important;
                    color: #f8fafc !important;
                    padding: 6px !important;
                    z-index: 50 !important;
                    max-height: 240px !important;
                    overflow-y: auto !important;
                    overflow-x: hidden !important;
                    overscroll-behavior: contain !important;
                    pointer-events: auto !important;
                }

                .plyr-protected-wrapper .plyr__menu__container::after {
                    border-top-color: rgba(15, 23, 42, 0.98) !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control {
                    border-radius: 8px !important;
                    color: #e2e8f0 !important;
                    font-size: 13px !important;
                    height: auto !important;
                    min-height: 32px !important;
                    min-width: 0 !important;
                    width: 100% !important;
                    padding: 6px 12px !important;
                    justify-content: flex-start !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control--forward {
                    padding-right: 28px !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control--back {
                    padding-left: 28px !important;
                    margin: 2px 0 6px 0 !important;
                    width: 100% !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control--back::before {
                    background: rgba(51, 65, 85, 0.75) !important;
                    box-shadow: none !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control[role="menuitemradio"] {
                    padding-left: 7px !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control[role="menuitemradio"]::before {
                    background: rgba(255, 255, 255, 0.18) !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control[role="menuitemradio"]::after {
                    left: 12px !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control[role="menuitemradio"][aria-checked="true"]::before {
                    background: #0284c7 !important;
                }

                .plyr-protected-wrapper .plyr__menu__container .plyr__control:hover {
                    background: rgba(2, 132, 199, 0.25) !important;
                    color: #ffffff !important;
                }

                /* ==============================================================
                 * MOBILE RESPONSIVE OPTIMIZATIONS (< 640px)
                 * ============================================================ */
                @media (max-width: 640px) {
                    /* Compact control bar on mobile screens */
                    .plyr-protected-wrapper .plyr--video .plyr__controls {
                        padding: 6px 8px 6px 8px !important;
                        gap: 2px !important;
                    }

                    .plyr-protected-wrapper .plyr__controls > .plyr__control,
                    .plyr-protected-wrapper .plyr__controls .plyr__menu > .plyr__control,
                    .plyr-protected-wrapper .plyr__controls .plyr__volume > .plyr__control {
                        padding: 4px 4px !important;
                        min-width: 26px !important;
                        height: 28px !important;
                        border-radius: 6px !important;
                    }

                    .plyr-protected-wrapper .plyr__menu__container {
                        max-height: 148px !important;
                    }

                    .plyr-protected-wrapper .plyr__menu__container .plyr__control {
                        font-size: 12px !important;
                        min-height: 28px !important;
                        padding: 5px 10px !important;
                    }

                    .plyr-protected-wrapper .plyr__menu__container .plyr__control--back {
                        padding-left: 26px !important;
                    }

                    .plyr-protected-wrapper .plyr__menu__container .plyr__control[role="menuitemradio"] {
                        padding-left: 7px !important;
                    }

                    .plyr-protected-wrapper .plyr__control[data-plyr="rewind"] {
                        margin-right: 1px !important;
                    }
                    .plyr-protected-wrapper .plyr__control[data-plyr="play"] {
                        margin-right: 1px !important;
                    }
                    .plyr-protected-wrapper .plyr__control[data-plyr="fast-forward"] {
                        margin-right: 4px !important;
                    }

                    .plyr-protected-wrapper .plyr__control[data-plyr="rewind"] svg,
                    .plyr-protected-wrapper .plyr__control[data-plyr="fast-forward"] svg,
                    .plyr-protected-wrapper .plyr__custom-seek-icon {
                        width: 16px !important;
                        height: 16px !important;
                    }

                    .plyr-protected-wrapper .plyr__control svg {
                        width: 16px !important;
                        height: 16px !important;
                    }

                    .plyr-protected-wrapper .plyr__time {
                        font-size: 10px !important;
                        padding: 0 2px !important;
                        letter-spacing: -0.02em !important;
                    }

                    /* Hide redundant duration text on mobile to keep progress bar wide */
                    .plyr-protected-wrapper .plyr__time--duration {
                        display: none !important;
                    }

                    /* Hide volume slider on mobile devices (phone volume hardware buttons used) */
                    .plyr-protected-wrapper .plyr__volume input[type="range"] {
                        display: none !important;
                    }
                    .plyr-protected-wrapper .plyr__volume {
                        width: auto !important;
                        max-width: 28px !important;
                        min-width: 0 !important;
                    }

                    /* Hide PiP button on mobile to save critical space */
                    .plyr-protected-wrapper .plyr__control[data-plyr="pip"] {
                        display: none !important;
                    }

                    /* Compact Quality dropdown toggle button */
                    .plyr-protected-wrapper .plyr__quality-container button {
                        height: 24px !important;
                        padding: 0 4px !important;
                        font-size: 9px !important;
                        border-radius: 5px !important;
                    }

                    /* Progress bar on mobile */
                    .plyr-protected-wrapper .plyr__controls .plyr__progress__container {
                        min-width: 45px !important;
                        margin: 0 2px !important;
                    }

                    .plyr-protected-wrapper .plyr--full-ui input[type="range"] {
                        height: 16px !important;
                    }


                }
            `}</style>
        </div>
    );
};
