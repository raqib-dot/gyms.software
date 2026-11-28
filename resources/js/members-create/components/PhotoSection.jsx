import React, { useEffect, useRef, useState } from 'react';
import { Camera, RefreshCw, UploadCloud, Video } from 'lucide-react';
import { FieldError, SectionCard } from './fields';

/**
 * Webcam capture plus drag & drop upload. Either path ends in the same place:
 * a data URL preview on this card and in the rail, submitted as photo_captured
 * (webcam) or as the original file (upload).
 */
export default function PhotoSection({ innerRef, photo, onPhotoChange, maxPhotoMb, error }) {
    const videoRef = useRef(null);
    const canvasRef = useRef(null);
    const fileInputRef = useRef(null);
    const streamRef = useRef(null);
    const [cameraOn, setCameraOn] = useState(false);
    const [cameraError, setCameraError] = useState(null);
    const [dragOver, setDragOver] = useState(false);

    const stopCamera = () => {
        streamRef.current?.getTracks().forEach((track) => track.stop());
        streamRef.current = null;
        setCameraOn(false);
    };

    useEffect(() => stopCamera, []);

    const startCamera = async () => {
        setCameraError(null);
        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
                audio: false,
            });
            streamRef.current = stream;
            setCameraOn(true);
            // The video element renders on the next tick once cameraOn flips.
            requestAnimationFrame(() => {
                if (videoRef.current) {
                    videoRef.current.srcObject = stream;
                }
            });
        } catch {
            setCameraError('Could not access the camera. Check browser permissions, or upload a photo instead.');
        }
    };

    const capturePhoto = () => {
        const video = videoRef.current;
        const canvas = canvasRef.current;
        if (!video || !canvas || !streamRef.current) {
            return;
        }
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0);
        const dataUrl = canvas.toDataURL('image/jpeg', 0.8);
        stopCamera();
        onPhotoChange({ source: 'camera', dataUrl, file: null });
    };

    const retake = () => {
        onPhotoChange(null);
        startCamera();
    };

    const acceptFile = (file) => {
        if (!file) {
            return;
        }
        if (!file.type.startsWith('image/')) {
            setCameraError('That file is not an image. Use PNG, JPG or GIF.');
            return;
        }
        if (file.size > maxPhotoMb * 1024 * 1024) {
            setCameraError(`That image is larger than ${maxPhotoMb}MB. Pick a smaller one.`);
            return;
        }
        setCameraError(null);
        stopCamera();
        const reader = new FileReader();
        reader.onload = (event) => {
            onPhotoChange({ source: 'upload', dataUrl: event.target.result, file });
        };
        reader.readAsDataURL(file);
    };

    const onDrop = (event) => {
        event.preventDefault();
        setDragOver(false);
        acceptFile(event.dataTransfer.files?.[0]);
    };

    return (
        <SectionCard
            id="mc-section-photo"
            innerRef={innerRef}
            icon={Camera}
            title="Member Photo"
            sub="Photo is used for sign-in verification and member identification."
        >
            <div className="mc-photo-grid">
                <div>
                    <div className="mc-camera-frame">
                        {photo ? (
                            <img className="mc-camera-media" src={photo.dataUrl} alt="Member photo preview" />
                        ) : cameraOn ? (
                            <video ref={videoRef} className="mc-camera-media" autoPlay playsInline muted />
                        ) : (
                            <div className="mc-camera-placeholder">
                                <span className="mc-camera-corners" aria-hidden="true" />
                                <Camera size={30} aria-hidden="true" />
                                <p>Camera preview</p>
                            </div>
                        )}
                        <canvas ref={canvasRef} className="mc-hidden" />
                    </div>

                    <div className="mc-photo-actions">
                        {!cameraOn && !photo && (
                            <button type="button" className="mc-btn mc-btn-primary" onClick={startCamera}>
                                <Video size={14} aria-hidden="true" /> Start Camera
                            </button>
                        )}
                        {cameraOn && (
                            <button type="button" className="mc-btn mc-btn-primary" onClick={capturePhoto}>
                                <Camera size={14} aria-hidden="true" /> Capture Photo
                            </button>
                        )}
                        {(photo || cameraOn) && (
                            <button type="button" className="mc-btn mc-btn-ghost" onClick={retake}>
                                <RefreshCw size={14} aria-hidden="true" /> Retake
                            </button>
                        )}
                    </div>
                </div>

                <div className="mc-upload-col">
                    <p className="mc-upload-title">Upload or drag &amp; drop</p>
                    <div
                        className={`mc-dropzone${dragOver ? ' is-over' : ''}`}
                        onDragOver={(event) => { event.preventDefault(); setDragOver(true); }}
                        onDragLeave={() => setDragOver(false)}
                        onDrop={onDrop}
                    >
                        <UploadCloud size={30} aria-hidden="true" />
                        <p>
                            Drag &amp; drop an image here
                            <br />
                            or{' '}
                            <button type="button" className="mc-link" onClick={() => fileInputRef.current?.click()}>
                                browse
                            </button>
                            {' '}to upload
                        </p>
                        <button type="button" className="mc-btn mc-btn-ghost" onClick={() => fileInputRef.current?.click()}>
                            Browse Files
                        </button>
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept="image/*"
                            className="mc-hidden"
                            onChange={(event) => {
                                acceptFile(event.target.files?.[0]);
                                event.target.value = '';
                            }}
                        />
                    </div>
                    <p className="mc-hint">PNG, JPG, GIF up to {maxPhotoMb}MB</p>
                </div>
            </div>
            <FieldError error={cameraError || error} />
        </SectionCard>
    );
}
