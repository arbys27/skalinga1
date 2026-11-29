import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Amplify } from 'aws-amplify';
import { ThemeProvider } from '@aws-amplify/ui-react';
import { FaceLivenessDetector } from '@aws-amplify/ui-react-liveness';
import '@aws-amplify/ui-react/styles.css';
import '@aws-amplify/ui-react-liveness/styles.css';

const mount = document.getElementById('photo-liveness');
const startButton = document.getElementById('start-liveness');
const consentCheckbox = document.getElementById('photo-consent');
const statusMessage = document.getElementById('photo-status');
let csrfToken = '';
let amplifyConfigured = false;
let requestPending = false;
let activeSession = false;

function showStatus(message, type) {
  statusMessage.textContent = message;
  statusMessage.className = `photo-status${type ? ` ${type}` : ''}`;
}

function updateStartButton() {
  startButton.disabled = requestPending || activeSession || !consentCheckbox.checked;
}

function PhotoLivenessApp() {
  const [session, setSession] = useState(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    window.PhotoLiveness = {
      async start() {
        if (requestPending) {
          return;
        }
        if (!consentCheckbox.checked) {
          showStatus('Please review and accept the photo consent before continuing.', 'error');
          return;
        }
        requestPending = true;
        setBusy(true);
        updateStartButton();
        showStatus('Preparing a secure liveness session…');
        try {
          const csrfResponse = await fetch('api/csrf_token.php', {
            credentials: 'same-origin',
            cache: 'no-store'
          });
          const csrfData = await csrfResponse.json();
          if (!csrfResponse.ok || !csrfData.success || !csrfData.csrf_token) {
            throw new Error('Unable to prepare a secure request. Please reload and try again.');
          }
          csrfToken = csrfData.csrf_token;

          const response = await fetch('api/photo/create_liveness_session.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
              'X-CSRF-Token': csrfToken
            },
            body: new URLSearchParams({ photo_consent: '1' })
          });
          const data = await response.json();
          if (!response.ok || !data.success) {
            throw new Error(data.message || 'Unable to start liveness verification.');
          }
          if (data.already_verified) {
            showStatus('Your photo is already verified. Opening your youth portal…', 'success');
            window.location.assign(data.redirect || 'youth-portal.html');
            return;
          }

          if (!amplifyConfigured) {
            Amplify.configure({
              Auth: {
                Cognito: {
                  identityPoolId: data.identity_pool_id,
                  allowGuestAccess: true
                }
              }
            });
            amplifyConfigured = true;
          }
          mount.hidden = false;
          activeSession = true;
          setSession({
            sessionId: data.session_id,
            region: data.region
          });
          showStatus('Follow the on-screen prompts to complete the live selfie check.');
        } catch (error) {
          activeSession = false;
          setSession(null);
          mount.hidden = true;
          showStatus(error.message || 'Unable to start liveness verification. Please try again.', 'error');
        } finally {
          requestPending = false;
          setBusy(false);
          updateStartButton();
        }
      }
    };
  }, []);

  async function completeSession() {
    if (requestPending) {
      return;
    }
    requestPending = true;
    setBusy(true);
    updateStartButton();
    showStatus('Checking your liveness result securely…');
    try {
      const response = await fetch('api/photo/complete_liveness.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({ session_id: session.sessionId })
      });
      const data = await response.json();
      if (!response.ok || !data.success) {
        activeSession = false;
        setSession(null);
        mount.hidden = true;
        showStatus(data.message || 'Liveness could not be verified. Please try a new capture.', 'error');
        return;
      }
      showStatus('Your live selfie is verified. Opening your youth portal…', 'success');
      window.setTimeout(() => {
        window.location.assign(data.redirect || 'youth-portal.html');
      }, 700);
    } catch (error) {
      activeSession = false;
      setSession(null);
      mount.hidden = true;
      showStatus('We could not confirm the result. Please start a new capture to retry.', 'error');
    } finally {
      requestPending = false;
      setBusy(false);
      updateStartButton();
    }
  }

  function handleSdkError() {
    activeSession = false;
    setSession(null);
    mount.hidden = true;
    updateStartButton();
    showStatus('The camera check did not finish. Please allow camera access and start a new capture.', 'error');
  }

  function handleCancel() {
    activeSession = false;
    setSession(null);
    mount.hidden = true;
    updateStartButton();
    showStatus('Capture cancelled. You can start a new liveness check when ready.');
  }

  return (
    <ThemeProvider>
      {session && (
        <FaceLivenessDetector
          sessionId={session.sessionId}
          region={session.region}
          onAnalysisComplete={completeSession}
          onError={handleSdkError}
          onUserCancel={handleCancel}
        />
      )}
      {busy && <span className="visually-hidden" role="status">Verification in progress</span>}
    </ThemeProvider>
  );
}

createRoot(mount).render(<PhotoLivenessApp />);
startButton.addEventListener('click', () => {
  if (window.PhotoLiveness) {
    window.PhotoLiveness.start();
  }
});
consentCheckbox.addEventListener('change', () => {
  updateStartButton();
});
