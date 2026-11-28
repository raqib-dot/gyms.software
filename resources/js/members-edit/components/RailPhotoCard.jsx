import React, { useRef } from 'react';
import { Camera, User } from 'lucide-react';

export default function RailPhotoCard({ member, photoDraft, onPhotoDraft, maxPhotoMb }) {
    const inputRef = useRef(null);

    const pickFile = (event) => {
        const file = event.target.files?.[0];
        if (!file) {
            return;
        }
        if (file.size > maxPhotoMb * 1024 * 1024) {
            window.alert(`That photo is larger than ${maxPhotoMb} MB. Pick a smaller one.`);
            event.target.value = '';

            return;
        }
        const reader = new FileReader();
        reader.onload = () => onPhotoDraft({ file, dataUrl: String(reader.result) });
        reader.readAsDataURL(file);
    };

    const photoSrc = photoDraft?.dataUrl ?? member.photoUrl;

    return (
        <section className="mc-card">
            <div className="mc-rail-identity">
                <div className="mc-rail-avatar me-avatar">
                    {photoSrc
                        ? <img src={photoSrc} alt={member.name} />
                        : <span className="me-avatar-initials">{member.initials || <User size={28} />}</span>}
                    <span className="mc-rail-avatar-cam" aria-hidden="true">
                        <Camera size={12} />
                    </span>
                </div>
                <p className="mc-rail-name">{member.name}</p>
                <p className="mc-rail-status">Member</p>
                <button type="button" className="mc-btn mc-btn-ghost me-photo-btn" onClick={() => inputRef.current?.click()}>
                    <Camera size={14} aria-hidden="true" /> Change Photo
                </button>
                {photoDraft && <p className="mc-hint me-photo-hint">New photo is applied when you press Save Changes.</p>}
                <input
                    ref={inputRef}
                    type="file"
                    accept="image/*"
                    className="mc-hidden"
                    onChange={pickFile}
                />
            </div>
        </section>
    );
}
