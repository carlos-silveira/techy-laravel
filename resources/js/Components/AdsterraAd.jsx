import React from 'react';

const SLOT_CONFIG = {
    '728x90': { width: 728, height: 90, src: '/sponsor-frame/728x90' },
    '300x250': { width: 300, height: 250, src: '/sponsor-frame/300x250' },
    '320x50': { width: 320, height: 50, src: '/sponsor-frame/320x50' },
    native: { width: 728, height: 90, src: '/sponsor-frame/728x90' },
};

const AdsterraAd = ({ type = '300x250', className = '' }) => {
    const config = SLOT_CONFIG[type] || SLOT_CONFIG['300x250'];

    return (
        <div className={`flex justify-center items-center overflow-hidden my-6 ${className}`}>
            <iframe
                src={config.src}
                width={config.width}
                height={config.height}
                frameBorder="0"
                scrolling="no"
                loading="lazy"
                sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox allow-same-origin allow-forms allow-top-navigation-by-user-activation"
                className="max-w-full"
                title={`Adsterra Ad ${type}`}
            />
        </div>
    );
};

export default AdsterraAd;
