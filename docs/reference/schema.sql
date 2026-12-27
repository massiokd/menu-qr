-- docs/reference/schema.sql
-- REFERENCE ONLY — ne pas appliquer tel quel sur un environnement sans relecture.
-- Source : pg_dump --schema-only PostgreSQL 16.16, nettoye le 2026-12-23.
-- Retires par rapport au dump brut : lignes \restrict / \unrestrict (token), OWNER TO,
-- ACL / DEFAULT PRIVILEGES, blocs SET initiaux, CREATE SCHEMA public.
-- Regeneration : pg_dump "$DB_URL" --schema-only --no-owner --no-privileges --no-comments
--   > docs/reference/schema.sql  (puis retirer les lignes \restrict / \unrestrict)
-- Resume humain : docs/reference/database.md

CREATE FUNCTION public.invoices_immutable() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
  IF TG_OP = 'DELETE' AND current_setting('fennec.allow_invoice_delete', true) = '1' THEN
    RETURN OLD;
  END IF;
  RAISE EXCEPTION 'Une facture émise ne peut ni être modifiée ni supprimée (émettre un avoir).';
END;
$$;

CREATE FUNCTION public.rls_auto_enable() RETURNS event_trigger
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path TO 'pg_catalog'
    AS $$
DECLARE
  cmd record;
  tbl name;
BEGIN
  FOR cmd IN
    SELECT *
    FROM pg_event_trigger_ddl_commands()
    WHERE command_tag IN ('CREATE TABLE', 'CREATE TABLE AS', 'SELECT INTO')
      AND object_type IN ('table','partitioned table')
  LOOP
     IF cmd.schema_name IS NOT NULL AND cmd.schema_name IN ('public') AND cmd.schema_name NOT IN ('pg_catalog','information_schema') AND cmd.schema_name NOT LIKE 'pg_toast%' AND cmd.schema_name NOT LIKE 'pg_temp%' THEN
      BEGIN
        SELECT c.relname INTO tbl FROM pg_catalog.pg_class c WHERE c.oid = cmd.objid;
        EXECUTE format('alter table if exists %I.%I enable row level security', cmd.schema_name, tbl);
        RAISE LOG 'rls_auto_enable: enabled RLS on %', cmd.object_identity;
      EXCEPTION
        WHEN OTHERS THEN
          RAISE LOG 'rls_auto_enable: failed to enable RLS on %', cmd.object_identity;
      END;
     ELSE
        RAISE LOG 'rls_auto_enable: skip % (either system schema or not in enforced list: %.)', cmd.object_identity, cmd.schema_name;
     END IF;
  END LOOP;
END;
$$;

CREATE FUNCTION public.set_updated_at() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$;

CREATE TABLE public.admin_notification_reads (
    id integer NOT NULL,
    notification_id integer NOT NULL,
    restaurant_id integer NOT NULL,
    read_at timestamp without time zone DEFAULT now() NOT NULL
);

CREATE SEQUENCE public.admin_notification_reads_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.admin_notification_reads_id_seq OWNED BY public.admin_notification_reads.id;

CREATE TABLE public.admin_notifications (
    id integer NOT NULL,
    title character varying(150) NOT NULL,
    message text NOT NULL,
    notif_type character varying(20) DEFAULT 'info'::character varying NOT NULL,
    target_restaurant_id integer,
    created_at timestamp without time zone DEFAULT now() NOT NULL
);

CREATE SEQUENCE public.admin_notifications_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.admin_notifications_id_seq OWNED BY public.admin_notifications.id;

CREATE TABLE public.app_settings (
    key character varying(50) NOT NULL,
    value text NOT NULL
);

CREATE TABLE public.categories (
    id integer NOT NULL,
    restaurant_id integer NOT NULL,
    nom character varying(100) NOT NULL,
    ordre integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    nom_ar character varying(100),
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    image_url character varying,
    nom_en character varying,
    predefined_slug character varying
);

CREATE SEQUENCE public.categories_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.categories_id_seq OWNED BY public.categories.id;

CREATE TABLE public.invoice_counters (
    year integer NOT NULL,
    doc_type character varying(10) NOT NULL,
    last_seq integer DEFAULT 0 NOT NULL
);

CREATE TABLE public.invoices (
    id integer NOT NULL,
    doc_type character varying(10) DEFAULT 'facture'::character varying NOT NULL,
    year integer NOT NULL,
    seq integer NOT NULL,
    number character varying(30) NOT NULL,
    restaurant_id integer,
    payment_id integer,
    credit_of integer,
    issued_at timestamp without time zone NOT NULL,
    period_start timestamp without time zone,
    period_end timestamp without time zone,
    payment_method character varying(40),
    payment_label character varying(160) NOT NULL,
    paid_at timestamp without time zone NOT NULL,
    seller jsonb NOT NULL,
    buyer jsonb NOT NULL,
    lines jsonb NOT NULL,
    total_ttc numeric(12,2) NOT NULL,
    total_letters text NOT NULL,
    vat_mention character varying(120) DEFAULT 'TVA non applicable'::character varying NOT NULL,
    CONSTRAINT invoices_doc_type_check CHECK (((doc_type)::text = ANY ((ARRAY['facture'::character varying, 'avoir'::character varying, 'bon'::character varying])::text[])))
);

CREATE SEQUENCE public.invoices_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.invoices_id_seq OWNED BY public.invoices.id;

CREATE TABLE public.item_supplements (
    id integer NOT NULL,
    item_id integer NOT NULL,
    nom_fr character varying(150) NOT NULL,
    nom_ar character varying(150),
    nom_en character varying(150),
    prix numeric(10,2) DEFAULT 0 NOT NULL,
    ordre integer DEFAULT 0 NOT NULL,
    CONSTRAINT item_supplements_prix_check CHECK ((prix >= (0)::numeric))
);

CREATE SEQUENCE public.item_supplements_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.item_supplements_id_seq OWNED BY public.item_supplements.id;

CREATE TABLE public.items (
    id integer NOT NULL,
    category_id integer NOT NULL,
    nom character varying(150) NOT NULL,
    description text,
    prix numeric(10,2) NOT NULL,
    image_url character varying(512),
    disponible boolean DEFAULT true NOT NULL,
    ordre integer DEFAULT 0 NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    nom_ar character varying(150),
    description_ar text,
    ancien_prix numeric,
    nom_en character varying,
    description_en text,
    tags character varying,
    CONSTRAINT items_prix_check CHECK ((prix >= (0)::numeric))
);

CREATE SEQUENCE public.items_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.items_id_seq OWNED BY public.items.id;

CREATE TABLE public.menu_scans (
    id integer NOT NULL,
    restaurant_id integer,
    scanned_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

CREATE SEQUENCE public.menu_scans_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.menu_scans_id_seq OWNED BY public.menu_scans.id;

CREATE TABLE public.payments (
    id integer NOT NULL,
    restaurant_id integer,
    plan character varying(50) NOT NULL,
    montant integer NOT NULL,
    statut character varying(20) DEFAULT 'en_attente'::character varying,
    reference character varying(255),
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP,
    receipt_url character varying(512),
    admin_note text,
    refunded_amount numeric(12,2) DEFAULT 0 NOT NULL,
    refund_reason text,
    refunded_at timestamp with time zone,
    payment_method character varying(50) DEFAULT 'ccp_baridimob'::character varying,
    chargily_checkout_id character varying(255)
);

CREATE SEQUENCE public.payments_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.payments_id_seq OWNED BY public.payments.id;

CREATE TABLE public.predefined_categories (
    id integer NOT NULL,
    slug character varying(80) NOT NULL,
    nom_fr character varying(150) NOT NULL,
    nom_ar character varying(150) NOT NULL,
    nom_en character varying(150) NOT NULL,
    group_key character varying(40) NOT NULL,
    emoji_fallback character varying(10) DEFAULT '🍽️'::character varying NOT NULL,
    image_url character varying(500),
    ordre integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL
);

CREATE SEQUENCE public.predefined_categories_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.predefined_categories_id_seq OWNED BY public.predefined_categories.id;

CREATE TABLE public.predefined_supplements (
    id integer NOT NULL,
    nom_fr character varying(150) NOT NULL,
    nom_ar character varying(150) NOT NULL,
    nom_en character varying(150) NOT NULL,
    icon_slug character varying(40),
    category_hint character varying(40),
    ordre integer DEFAULT 0 NOT NULL,
    is_active boolean DEFAULT true NOT NULL
);

CREATE SEQUENCE public.predefined_supplements_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.predefined_supplements_id_seq OWNED BY public.predefined_supplements.id;

CREATE TABLE public.referrer_payouts (
    id integer NOT NULL,
    referrer_name character varying(255) NOT NULL,
    payout_month character varying(7) NOT NULL,
    amount_paid numeric(12,2) DEFAULT 0 NOT NULL,
    is_paid boolean DEFAULT false NOT NULL,
    paid_at timestamp with time zone,
    notes text
);

CREATE SEQUENCE public.referrer_payouts_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.referrer_payouts_id_seq OWNED BY public.referrer_payouts.id;

CREATE TABLE public.referrers (
    id integer NOT NULL,
    name character varying(255) NOT NULL,
    default_commission numeric(5,2) DEFAULT 0 NOT NULL,
    created_at timestamp with time zone DEFAULT now()
);

CREATE SEQUENCE public.referrers_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.referrers_id_seq OWNED BY public.referrers.id;

CREATE TABLE public.restaurants (
    id integer NOT NULL,
    nom character varying(150) NOT NULL,
    slug character varying(150) NOT NULL,
    telephone character varying(20),
    whatsapp character varying(20),
    email character varying(150),
    adresse character varying(255),
    logo_url character varying(512),
    plan character varying(20) DEFAULT 'trial'::character varying NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    expires_at timestamp without time zone,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    theme character varying(50) DEFAULT 'classique'::character varying,
    slogan character varying(255) DEFAULT 'Découvrez notre carte'::character varying,
    instagram_url character varying(255),
    facebook_url character varying(255),
    font_family character varying(50) DEFAULT 'Plus Jakarta Sans'::character varying,
    nom_ar character varying(150),
    slogan_ar character varying(255),
    scan_count integer DEFAULT 0,
    subscription_status character varying(20) DEFAULT 'active'::character varying,
    is_test boolean DEFAULT false,
    telephone_2 character varying,
    telephone_3 character varying,
    tiktok_url character varying,
    category_tags character varying,
    opening_hours jsonb DEFAULT '{}'::jsonb,
    google_maps_url character varying,
    referrer_name character varying,
    commission_percentage numeric DEFAULT 0,
    nom_en character varying,
    slogan_en character varying,
    is_early_adopter boolean DEFAULT false NOT NULL,
    billing_name character varying(160),
    billing_address character varying(300),
    billing_nif character varying(40),
    billing_rc character varying(60),
    billing_nis character varying(40),
    billing_activity character varying(160),
    google_review_url character varying(500),
    wifi_name character varying(64),
    wifi_password character varying(100),
    CONSTRAINT restaurants_plan_check CHECK (((plan)::text = ANY (ARRAY[('trial'::character varying)::text, ('monthly'::character varying)::text, ('3_months'::character varying)::text, ('yearly'::character varying)::text, ('lifetime'::character varying)::text])))
);

CREATE SEQUENCE public.restaurants_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.restaurants_id_seq OWNED BY public.restaurants.id;

CREATE TABLE public.suggestions (
    id integer NOT NULL,
    restaurant_id integer,
    message text NOT NULL,
    statut character varying DEFAULT 'nouveau'::character varying,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

CREATE SEQUENCE public.suggestions_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.suggestions_id_seq OWNED BY public.suggestions.id;

CREATE TABLE public.users (
    id integer NOT NULL,
    restaurant_id integer,
    email character varying(150) NOT NULL,
    password_hash character varying(255) NOT NULL,
    role character varying(20) DEFAULT 'gerant'::character varying NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    failed_attempts integer DEFAULT 0,
    lockout_until timestamp without time zone,
    reset_token character varying(255),
    reset_expires timestamp without time zone,
    reset_last_request timestamp without time zone,
    email_token character varying(255),
    email_verified boolean DEFAULT false,
    email_token_expires timestamp without time zone,
    CONSTRAINT users_role_check CHECK (((role)::text = ANY (ARRAY[('super_admin'::character varying)::text, ('gerant'::character varying)::text])))
);

CREATE SEQUENCE public.users_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;

ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;

ALTER TABLE ONLY public.admin_notification_reads ALTER COLUMN id SET DEFAULT nextval('public.admin_notification_reads_id_seq'::regclass);
ALTER TABLE ONLY public.admin_notifications ALTER COLUMN id SET DEFAULT nextval('public.admin_notifications_id_seq'::regclass);
ALTER TABLE ONLY public.categories ALTER COLUMN id SET DEFAULT nextval('public.categories_id_seq'::regclass);
ALTER TABLE ONLY public.invoices ALTER COLUMN id SET DEFAULT nextval('public.invoices_id_seq'::regclass);
ALTER TABLE ONLY public.item_supplements ALTER COLUMN id SET DEFAULT nextval('public.item_supplements_id_seq'::regclass);
ALTER TABLE ONLY public.items ALTER COLUMN id SET DEFAULT nextval('public.items_id_seq'::regclass);
ALTER TABLE ONLY public.menu_scans ALTER COLUMN id SET DEFAULT nextval('public.menu_scans_id_seq'::regclass);
ALTER TABLE ONLY public.payments ALTER COLUMN id SET DEFAULT nextval('public.payments_id_seq'::regclass);
ALTER TABLE ONLY public.predefined_categories ALTER COLUMN id SET DEFAULT nextval('public.predefined_categories_id_seq'::regclass);
ALTER TABLE ONLY public.predefined_supplements ALTER COLUMN id SET DEFAULT nextval('public.predefined_supplements_id_seq'::regclass);
ALTER TABLE ONLY public.referrer_payouts ALTER COLUMN id SET DEFAULT nextval('public.referrer_payouts_id_seq'::regclass);
ALTER TABLE ONLY public.referrers ALTER COLUMN id SET DEFAULT nextval('public.referrers_id_seq'::regclass);
ALTER TABLE ONLY public.restaurants ALTER COLUMN id SET DEFAULT nextval('public.restaurants_id_seq'::regclass);
ALTER TABLE ONLY public.suggestions ALTER COLUMN id SET DEFAULT nextval('public.suggestions_id_seq'::regclass);
ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);

ALTER TABLE ONLY public.admin_notification_reads
    ADD CONSTRAINT admin_notification_reads_notification_id_restaurant_id_key UNIQUE (notification_id, restaurant_id);

ALTER TABLE ONLY public.admin_notification_reads
    ADD CONSTRAINT admin_notification_reads_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.admin_notifications
    ADD CONSTRAINT admin_notifications_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.app_settings
    ADD CONSTRAINT app_settings_pkey PRIMARY KEY (key);

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.invoice_counters
    ADD CONSTRAINT invoice_counters_pkey PRIMARY KEY (year, doc_type);

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_number_key UNIQUE (number);

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.invoices
    ADD CONSTRAINT invoices_year_doc_type_seq_key UNIQUE (year, doc_type, seq);

ALTER TABLE ONLY public.item_supplements
    ADD CONSTRAINT item_supplements_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.items
    ADD CONSTRAINT items_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.menu_scans
    ADD CONSTRAINT menu_scans_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.predefined_categories
    ADD CONSTRAINT predefined_categories_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.predefined_categories
    ADD CONSTRAINT predefined_categories_slug_key UNIQUE (slug);

ALTER TABLE ONLY public.predefined_supplements
    ADD CONSTRAINT predefined_supplements_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.referrer_payouts
    ADD CONSTRAINT referrer_payouts_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.referrer_payouts
    ADD CONSTRAINT referrer_payouts_referrer_name_payout_month_key UNIQUE (referrer_name, payout_month);

ALTER TABLE ONLY public.referrers
    ADD CONSTRAINT referrers_name_key UNIQUE (name);

ALTER TABLE ONLY public.referrers
    ADD CONSTRAINT referrers_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.restaurants
    ADD CONSTRAINT restaurants_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.restaurants
    ADD CONSTRAINT restaurants_slug_key UNIQUE (slug);

ALTER TABLE ONLY public.suggestions
    ADD CONSTRAINT suggestions_pkey PRIMARY KEY (id);

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT uq_cat_resto_nom UNIQUE (restaurant_id, nom);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_email_key UNIQUE (email);

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);

CREATE INDEX idx_cat_ordre ON public.categories USING btree (restaurant_id, ordre);
CREATE INDEX idx_invoices_resto ON public.invoices USING btree (restaurant_id, id DESC);
CREATE INDEX idx_item_ordre ON public.items USING btree (category_id, ordre);
CREATE INDEX idx_item_supplements_item ON public.item_supplements USING btree (item_id);
CREATE INDEX idx_payments_chargily ON public.payments USING btree (chargily_checkout_id);
CREATE INDEX idx_payments_resto_statut ON public.payments USING btree (restaurant_id, statut);
CREATE INDEX idx_resto_public ON public.restaurants USING btree (is_active, plan, expires_at);
CREATE INDEX idx_scans_resto_date ON public.menu_scans USING btree (restaurant_id, scanned_at);
CREATE INDEX idx_users_email_lower ON public.users USING btree (lower((email)::text));
CREATE INDEX idx_users_resto ON public.users USING btree (restaurant_id);
CREATE UNIQUE INDEX uq_invoices_payment ON public.invoices USING btree (payment_id, doc_type) WHERE (payment_id IS NOT NULL);

CREATE TRIGGER trg_categories_updated_at BEFORE UPDATE ON public.categories FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();
CREATE TRIGGER trg_invoices_immutable BEFORE DELETE OR UPDATE ON public.invoices FOR EACH ROW EXECUTE FUNCTION public.invoices_immutable();
CREATE TRIGGER trg_items_updated_at BEFORE UPDATE ON public.items FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();
CREATE TRIGGER trg_restaurants_updated_at BEFORE UPDATE ON public.restaurants FOR EACH ROW EXECUTE FUNCTION public.set_updated_at();

ALTER TABLE ONLY public.admin_notification_reads
    ADD CONSTRAINT admin_notification_reads_notification_id_fkey FOREIGN KEY (notification_id) REFERENCES public.admin_notifications(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.admin_notification_reads
    ADD CONSTRAINT admin_notification_reads_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.admin_notifications
    ADD CONSTRAINT admin_notifications_target_restaurant_id_fkey FOREIGN KEY (target_restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.item_supplements
    ADD CONSTRAINT item_supplements_item_id_fkey FOREIGN KEY (item_id) REFERENCES public.items(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.items
    ADD CONSTRAINT items_category_id_fkey FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.menu_scans
    ADD CONSTRAINT menu_scans_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.payments
    ADD CONSTRAINT payments_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE SET NULL;

ALTER TABLE ONLY public.suggestions
    ADD CONSTRAINT suggestions_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_restaurant_id_fkey FOREIGN KEY (restaurant_id) REFERENCES public.restaurants(id) ON DELETE CASCADE;

ALTER TABLE public.admin_notification_reads ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.admin_notifications ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.app_settings ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.categories ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.invoice_counters ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.invoices ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.item_supplements ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.items ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.menu_scans ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.payments ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.predefined_categories ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.predefined_supplements ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.referrer_payouts ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.referrers ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.restaurants ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.suggestions ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;
