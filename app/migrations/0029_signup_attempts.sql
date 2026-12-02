-- Throttle for POST /inscription (the join wizard's first step). Each attempt
-- looks the email up in Balle Jaune and, for a newcomer, creates an
-- application and emails a resume link — so without a limit anyone could make
-- the club send unlimited mail to any address and probe who is a member.
--
-- One row per attempt that passed CSRF and form validation; rows older than a
-- day are pruned on the next attempt (the email is personal data, kept only as
-- long as the limiter needs it). See App\Service\SignupRateLimiter.

CREATE TABLE signup_attempts (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email      VARCHAR(255) NOT NULL,
    ip         VARCHAR(45)  NOT NULL,
    created_at DATETIME     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_signup_attempts_email (email, created_at),
    KEY idx_signup_attempts_ip (ip, created_at),
    KEY idx_signup_attempts_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
