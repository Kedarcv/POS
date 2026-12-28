// The only part of the desktop app that an update cannot replace, so it stays
// small: pick the newest version that works and hand over to it.
const { app } = require('electron');
const path = require('path');
const releases = require('./releases.cjs');

const dataDir = app.getPath('userData');
const installedDir = app.isPackaged ? process.resourcesPath : path.join(__dirname, '..');

// A second copy only brings the first one to the front. It must not count as
// an attempt to start an update.
if (!app.requestSingleInstanceLock()) {
    app.quit();
} else {
    const release = app.isPackaged
        ? releases.choose(dataDir, installedDir)
        : { version: 0, root: installedDir, isInstalled: true, isNew: false };

    const restart = () => { app.relaunch(); app.exit(0); };

    global.beamlink = {
        ...release,
        installedDir,
        releases,
        // Updates have no node_modules of their own.
        require,
        confirm: () => { if (!release.isInstalled) releases.confirm(dataDir, release.version); },
        // True when another version is going to be tried instead.
        fallBack: () => {
            if (!release.isNew) return false;
            releases.giveUp(dataDir, release.version);
            return true;
        },
        restart,
    };

    try {
        require(release.isInstalled ? './main.cjs' : path.join(release.root, 'electron', 'main.cjs'));
    } catch (err) {
        if (!global.beamlink.fallBack()) throw err;
        restart();
    }
}
