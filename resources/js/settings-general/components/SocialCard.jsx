import React from 'react';
import { Facebook, Instagram, Linkedin, Music2, Twitter, Youtube } from 'lucide-react';
import { Card, Field } from './ui.jsx';

const NETWORKS = [
    { key: 'facebook', label: 'Facebook', icon: Facebook, color: '#1877f2', placeholder: 'facebook.com/yourgym' },
    { key: 'twitter', label: 'Twitter / X', icon: Twitter, color: '#0f172a', placeholder: 'twitter.com/yourgym' },
    { key: 'instagram', label: 'Instagram', icon: Instagram, color: '#e1306c', placeholder: 'instagram.com/yourgym' },
    { key: 'tiktok', label: 'TikTok', icon: Music2, color: '#0f172a', placeholder: 'tiktok.com/@yourgym' },
    { key: 'youtube', label: 'YouTube', icon: Youtube, color: '#ff0000', placeholder: 'youtube.com/@yourgym' },
    { key: 'linkedin', label: 'LinkedIn', icon: Linkedin, color: '#0a66c2', placeholder: 'linkedin.com/company/yourgym' },
];

export default function SocialCard({ social = {}, errors, disabled, onChange }) {
    return (
        <Card
            id="gs-social"
            title="Contact & social media"
            description="Where members can find your gym online."
        >
            <div className="gs-grid">
                {NETWORKS.map(({ key, label, icon: Icon, color, placeholder }) => (
                    <Field key={key} label={label} htmlFor={`gs-social-${key}`} error={errors[`social.${key}`]}>
                        <div className="gs-input-group">
                            <span className="gs-social-icon" style={{ color }}>
                                <Icon size={16} aria-hidden="true" />
                            </span>
                            <input
                                id={`gs-social-${key}`}
                                className="gs-input"
                                value={social[key] ?? ''}
                                disabled={disabled}
                                placeholder={placeholder}
                                aria-invalid={errors[`social.${key}`] ? 'true' : undefined}
                                onChange={(event) => onChange(key, event.target.value)}
                            />
                        </div>
                    </Field>
                ))}
            </div>
        </Card>
    );
}
